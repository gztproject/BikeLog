#!/usr/bin/env bash
set -euo pipefail

# Installs a tagged release in place.
#
#   bash Update.sh            asks which tag to install
#   bash Update.sh -v <tag>   installs without asking; /admin/update runs this
#
# A failed update leaves the server on the release it was running:
#
# - Only one update runs at a time (var/update.lock).
# - Before any file changes, the release is checked against this server (PHP
#   version and extensions, and composer's own check of the lock file). If the
#   check fails the script stops and nothing is changed.
# - The database is dumped to var/update-backups/ with the installed release,
#   when a dump tool for it is installed. The dump is never restored by this
#   script: it is there for the administrator.
# - vendor/, public/build/, public/bundles/ and .env.local.php are copied to
#   var/update-rollback/ first. If a step after the checkout fails, the script
#   checks out the previous commit again, puts those copies back and rebuilds
#   the prod cache. That needs neither the network nor composer or npm.
# - Database migrations that already ran are not reverted. The output says
#   when that happened and where the dump is.
#
# What the script itself says is also written to var/log/update.log. When the
# terminal or web request that started it goes away, all output moves there
# and the update carries on.
#
# Exit status: 0 done, 1 refused before starting, 3 stopped with nothing
# changed, 4 failed and rolled back, 5 failed and the rollback is incomplete.
readonly EXIT_UNCHANGED=3
readonly EXIT_ROLLED_BACK=4
readonly EXIT_ROLLBACK_FAILED=5

# What "php bin/console app:database:backup" answers when this server has no
# dump tool for the configured database.
readonly EXIT_BACKUP_UNAVAILABLE=3

VER=""
while getopts ":v:" opt; do
	case "$opt" in
		v) VER="$OPTARG" ;;
		\?) echo "Invalid option -$OPTARG" >&2
			exit 1
			;;
		:) echo "Option -$OPTARG requires an argument." >&2
			exit 1
			;;
	esac
done

cd "$(dirname "$(readlink -f "$0")")"

export APP_ENV=prod
export APP_DEBUG=0

# 1 when started with -v: progress and the result are then printed as lines
# that /admin/update parses.
UNATTENDED=0

# check: nothing is changed yet. install: files are being replaced.
# rollback: the previous release is being restored. done: installed.
PHASE=check
CURRENT_STEP=""
CURRENT_STEP_TITLE=""
LAST_PERCENT=0
OUTPUT_DETACHED=0

TARGET=""
TARGET_SHA=""
PREV_SHA=""
PREV_BRANCH=""
PREV_NAME=""
SKIP_CHECKOUT=0
CHECKED_OUT=0
MIGRATE_STARTED=0
PREFLIGHT_SUMMARY=""

readonly ROLLBACK_DIR="var/update-rollback"
# Tracked local changes that this run discards, kept as a patch.
LOCAL_PATCH=""
readonly UPDATE_LOG="var/log/update.log"
readonly LOCK_FILE="var/update.lock"
# What an install replaces outside git and the database.
readonly SNAPSHOT_PATHS=(vendor public/build public/bundles .env.local.php)

readonly BACKUP_DIR="var/update-backups"
readonly BACKUP_KEEP=3
# The dump this run made, and one sentence on the backup for the result.
DB_BACKUP=""
BACKUP_NOTE=""
BACKUP_FAILURE=""

prompt() {
	local reply
	read -r -p "$1" reply </dev/tty
	printf '%s' "$reply"
}

is_prerelease() {
	[[ "$1" == *-* && "$1" != *-stable ]]
}

current_version() {
	git describe --tags --exact-match HEAD 2>/dev/null \
		|| git describe --tags --always HEAD 2>/dev/null \
		|| printf 'unknown'
}

# The user the script runs as; a container may have no name for it.
run_user() {
	whoami 2>/dev/null || id -u 2>/dev/null || printf 'unknown'
}

prepend_path() {
	[[ -d "$1" ]] || return 0
	case ":${PATH}:" in
		*":$1:"*) ;;
		*) PATH="$1:${PATH}" ;;
	esac
}

add_nvm_node_bin() {
	local nvm_nodes="${1}/.nvm/versions/node"
	[[ -d "$nvm_nodes" ]] || return 0
	local latest
	latest="$(find "$nvm_nodes" -mindepth 1 -maxdepth 1 -type d -name 'v*' | sort -V | tail -1)"
	[[ -n "$latest" && -x "${latest}/bin/node" ]] && prepend_path "${latest}/bin"
}

# sudo -u www-data -H replaces PATH. Node is often only in the operator's nvm.
setup_path() {
	prepend_path /usr/local/bin
	prepend_path /usr/bin
	add_nvm_node_bin "${HOME:-}"
	if [[ -n "${SUDO_USER:-}" ]]; then
		local sudo_home
		sudo_home="$(getent passwd "$SUDO_USER" | cut -d: -f6)"
		add_nvm_node_bin "$sudo_home"
		prepend_path "${sudo_home}/.local/bin"
		prepend_path "${sudo_home}/.volta/bin"
	fi
	export PATH
}

# Print one line to stdout (1) or stderr (2). When whoever reads the output is
# gone the write fails; the output then moves to a file, see detach_output.
emit() {
	printf '%s\n' "$2" >&"$1" 2>/dev/null && return 0
	detach_output
	printf '%s\n' "$2" >&"$1" 2>/dev/null || true
}

# Keep what the script itself says in the log file too. Once the output is
# detached it goes there anyway.
journal() {
	[[ "$OUTPUT_DETACHED" -eq 0 ]] || return 0
	printf '%s %s\n' "$(date '+%H:%M:%S')" "$1" >>"$UPDATE_LOG" 2>/dev/null || true
}

start_journal() {
	local size

	mkdir -p "$(dirname "$UPDATE_LOG")" 2>/dev/null || true
	if [[ -f "$UPDATE_LOG" ]]; then
		size="$(wc -c <"$UPDATE_LOG" 2>/dev/null || echo 0)"
		if [[ "$size" -gt 1048576 ]]; then
			# Shortened in place: a run whose output has moved here keeps
			# appending to this very file.
			tail -c 524288 "$UPDATE_LOG" >"${UPDATE_LOG}.tmp" 2>/dev/null \
				&& cat "${UPDATE_LOG}.tmp" >"$UPDATE_LOG" 2>/dev/null \
				|| true
			rm -f "${UPDATE_LOG}.tmp" 2>/dev/null || true
		fi
	fi
	printf '\n--- %s Update.sh started by %s (%s); installed: %s\n' \
		"$(date '+%Y-%m-%d %H:%M:%S')" "$(run_user)" "$1" "$(current_version)" >>"$UPDATE_LOG" 2>/dev/null || true
}

log() {
	emit 1 "$*"
	journal "$*"
}

warn() {
	emit 2 "$*"
	journal "$*"
}

progress() {
	local percent="$1"
	local step="$2"
	shift 2
	LAST_PERCENT="$percent"
	if [[ "$UNATTENDED" -eq 1 ]]; then
		emit 1 "__BL_PROGRESS__|${percent}|${step}|$*"
	else
		emit 1 ""
		emit 1 "$*"
	fi
	journal "[${percent}%] ${step}: $*"
}

begin_step() {
	CURRENT_STEP="$1"
	CURRENT_STEP_TITLE="$3"
	progress "$2" "$1" "$3"
}

# How the run ended, for /admin/update: outcome (updated, unchanged,
# rolled_back, rollback_failed), the step it ended in, flags (comma separated:
# migrations, backup, locked) and one line of detail.
result() {
	journal "Result: $1 at step \"$2\"${3:+ [$3]}${4:+: $4}"
	[[ "$UNATTENDED" -eq 1 ]] || return 0
	emit 1 "__BL_RESULT__|$1|$2|$3|$4"
}

# Stop while nothing has been changed yet.
stop_unchanged() {
	warn "$*"
	warn "Nothing was changed. Still running $(current_version)."
	result unchanged "$CURRENT_STEP" "" "$*"
	exit "$EXIT_UNCHANGED"
}

need_cmd() {
	if ! command -v "$1" >/dev/null 2>&1; then
		warn "Missing command: $1 (not in PATH for $(run_user))"
		warn "sudo resets PATH. Either install Node.js system-wide, or pass your PATH:"
		warn "  sudo -u www-data -H env PATH=\"\$PATH\" bash ./Update.sh"
		warn "Check as your own user: command -v node; command -v npm"
		warn "Nothing was changed. Still running $(current_version)."
		result unchanged "$CURRENT_STEP" "" "Missing command: $1 (not in PATH for $(run_user))"
		exit "$EXIT_UNCHANGED"
	fi
}

need_cmds() {
	need_cmd git
	need_cmd php
	need_cmd composer
	need_cmd npm
	need_cmd node
	log "Using php $(command -v php) ($(php -r 'echo PHP_VERSION;' 2>/dev/null || echo unknown)), node $(command -v node) ($(node -v)), npm $(command -v npm)"
}

version_ok() {
	[[ "$1" =~ ^v?[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.]+)?$ ]]
}

# Let only one update run at a time, whether it was started from the page or
# from a shell. The kernel drops the lock when this script ends, however it
# ends, so there is never a stale lock to clear by hand.
acquire_lock() {
	if ! command -v flock >/dev/null 2>&1; then
		log "flock is not installed, so this run cannot tell whether another update is running."
		return 0
	fi

	mkdir -p "$(dirname "$LOCK_FILE")" 2>/dev/null || true
	if ! { exec 9>>"$LOCK_FILE"; } 2>/dev/null; then
		log "Could not open ${LOCK_FILE}, so this run cannot tell whether another update is running."
		return 0
	fi

	flock -n 9
}

stop_locked() {
	warn "Another update is already running on this server. This run changed nothing."
	result unchanged "$CURRENT_STEP" locked "Another update is already running on this server."
	exit "$EXIT_UNCHANGED"
}

# Not with the lock: git may leave a garbage collection running in the
# background, and that would hold it long after the update has ended.
fetch_tags() {
	git fetch origin --tags --prune 9>&-
}

# Migrations the target release adds to the one that is installed.
new_migrations() {
	git diff --name-only --diff-filter=A "$PREV_SHA" "$TARGET_SHA" -- src/Migrations/ 2>/dev/null \
		| sed -n 's#^src/Migrations/\(.*\)\.php$#\1#p' \
		| paste -sd ' ' -
}

# Can this server install and run the release? Reads the release's own
# composer.json and composer.lock from git, so no file is changed.
preflight() {
	local tmp output status

	tmp="$(mktemp -d)" || {
		PREFLIGHT_SUMMARY="Could not create a temporary directory for the release check."
		return 1
	}

	if ! git show "${TARGET}:composer.json" >"${tmp}/composer.json" 2>/dev/null \
		|| ! git show "${TARGET}:composer.lock" >"${tmp}/composer.lock" 2>/dev/null; then
		rm -rf "$tmp"
		PREFLIGHT_SUMMARY="Release ${TARGET} has no composer.json or composer.lock to check."
		return 1
	fi

	# The PHP that is really installed. Composer below resolves as the PHP
	# version pinned in config.platform.php, so it cannot tell.
	status=0
	output="$(php bin/update-preflight.php "${tmp}/composer.json" "${tmp}/composer.lock" 2>&1)" || status=$?
	[[ -z "$output" ]] || log "$output"
	if [[ "$status" -ne 0 ]]; then
		rm -rf "$tmp"
		PREFLIGHT_SUMMARY="$(printf '%s\n' "$output" | sed -n 's/^Error: //p' | paste -sd ' ' -)"
		PREFLIGHT_SUMMARY="${PREFLIGHT_SUMMARY:-The release check could not run (exit status ${status}).}"
		PREFLIGHT_SUMMARY="This server cannot run ${TARGET}. ${PREFLIGHT_SUMMARY}"
		return 1
	fi

	# Composer's own verdict on the lock file: the check that refuses
	# "composer install" after the checkout, asked before it.
	status=0
	output="$(composer install --dry-run --no-dev --no-interaction --no-scripts --no-plugins --working-dir="$tmp" 2>&1)" || status=$?
	rm -rf "$tmp"
	if [[ "$status" -ne 0 ]]; then
		log "$output"
		PREFLIGHT_SUMMARY="Composer cannot install the packages of ${TARGET} on this server (see the log)."
		return 1
	fi

	log "This server meets the requirements of ${TARGET}."
}

# Dump the database with the release that is installed, before anything is
# changed. Returns 1 only when a dump was attempted and failed; a server
# without a dump tool carries on, and the output says so.
backup_database() {
	local label prefix output status=0 candidate

	if [[ "${UPDATE_WITHOUT_DB_BACKUP:-}" == "1" ]]; then
		BACKUP_NOTE="No database backup was made, because UPDATE_WITHOUT_DB_BACKUP=1 is set."
		log "$BACKUP_NOTE"
		return 0
	fi

	label="$(printf '%s' "$PREV_NAME" | tr -c 'A-Za-z0-9._-' '_')"
	prefix="${BACKUP_DIR}/db-$(date '+%Y%m%d-%H%M%S')-${label}"

	# The command adds the file extension and prints no connection details.
	output="$(php bin/console app:database:backup "$prefix" --keep="$BACKUP_KEEP" --env=prod --no-interaction 2>&1)" || status=$?
	[[ -z "$output" ]] || log "$output"

	if [[ "$status" -eq "$EXIT_BACKUP_UNAVAILABLE" ]]; then
		BACKUP_NOTE="No database backup was made: this server has no dump tool for the database."
		warn "$BACKUP_NOTE The update continues without one."
		return 0
	fi

	if [[ "$status" -eq 0 ]]; then
		for candidate in "${prefix}".*; do
			[[ -f "$candidate" ]] && DB_BACKUP="$candidate"
		done
		if [[ -n "$DB_BACKUP" ]]; then
			BACKUP_NOTE="A database backup from before the update is in ${DB_BACKUP}."
			return 0
		fi
		BACKUP_FAILURE="The backup command reported success, but ${prefix}.* does not exist."
		return 1
	fi

	BACKUP_FAILURE="$(printf '%s\n' "$output" | sed -n '/[^[:space:]]/p' | tail -1 | sed 's/^[[:space:]]*//')"
	BACKUP_FAILURE="${BACKUP_FAILURE:-The backup command ended with exit status ${status}.}"
	return 1
}

# Copy what the install replaces, so a rollback can put it back as it was.
take_snapshot() {
	local path

	rm -rf "$ROLLBACK_DIR" || return 1
	mkdir -p "$ROLLBACK_DIR" || return 1
	for path in "${SNAPSHOT_PATHS[@]}"; do
		if [[ -e "$path" ]]; then
			mkdir -p "${ROLLBACK_DIR}/$(dirname "$path")" || return 1
			cp -a "$path" "${ROLLBACK_DIR}/${path}" || return 1
		fi
	done

	if [[ "$SKIP_CHECKOUT" -eq 0 ]] && ! git diff --quiet HEAD --; then
		LOCAL_PATCH="var/update-discarded-changes-$(date '+%Y%m%d-%H%M%S').patch"
		git diff --binary HEAD -- >"$LOCAL_PATCH" || return 1
		log "The tracked local changes that the update discards are saved in ${LOCAL_PATCH}."
	fi

	: >"${ROLLBACK_DIR}/.complete" || return 1
}

restore_snapshot() {
	local path failed=0

	# Never delete vendor/ and the rest without a full copy to put back.
	[[ -f "${ROLLBACK_DIR}/.complete" ]] || return 1
	for path in "${SNAPSHOT_PATHS[@]}"; do
		rm -rf "$path" || failed=1
		if [[ -e "${ROLLBACK_DIR}/${path}" ]]; then
			mv "${ROLLBACK_DIR}/${path}" "$path" || failed=1
		fi
	done

	return "$failed"
}

# The steps that replace the installed release. Every command is checked by
# hand: the caller tests the result, and bash ignores "set -e" inside a function
# whose result is tested.
install_release() {
	if [[ "$SKIP_CHECKOUT" -eq 0 ]]; then
		begin_step checkout 40 "Checking out ${TARGET}."
		CHECKED_OUT=1
		git checkout --detach --force "$TARGET" || return 1
	fi

	begin_step composer 55 "Installing PHP dependencies."
	composer install --no-dev --optimize-autoloader --no-interaction --prefer-dist || return 1
	composer dump-env prod || return 1

	begin_step frontend 75 "Building the frontend."
	# Encore and webpack live in devDependencies; do not use --omit=dev.
	npm ci || return 1
	npm run build || return 1

	begin_step migrate 90 "Running database migrations."
	# composer install runs no scripts here, so the compiled container is still
	# the previous release's. The console of the new code must not boot from it.
	rm -rf var/cache/prod || return 1
	MIGRATE_STARTED=1
	php bin/console doctrine:migrations:migrate --no-interaction --env=prod || return 1

	begin_step cache 97 "Clearing application cache."
	php bin/console cache:clear --env=prod || return 1
}

# Return to the release that was installed before, then exit. Called when a
# step of install_release failed or the run was interrupted.
roll_back() {
	local reason="$1"
	local failed_step="$CURRENT_STEP"
	local problems=() flags=() notes=() migrations="" problem

	# From here every failure is recorded and reported, never fatal.
	set +e
	PHASE=rollback
	warn "${reason} Step: ${failed_step} (${CURRENT_STEP_TITLE})"
	progress "$LAST_PERCENT" rollback "Update failed at step \"${failed_step}\". Returning to ${PREV_NAME}."

	if [[ "$CHECKED_OUT" -eq 1 ]]; then
		log "Rollback: checking out ${PREV_NAME}."
		if [[ -n "$PREV_BRANCH" ]]; then
			git checkout --force "$PREV_BRANCH" || problems+=("git could not check out ${PREV_BRANCH} again.")
		else
			git checkout --detach --force "$PREV_SHA" || problems+=("git could not check out ${PREV_SHA} again.")
		fi

		if [[ -n "$LOCAL_PATCH" && -s "$LOCAL_PATCH" && "${#problems[@]}" -eq 0 ]]; then
			if git apply --whitespace=nowarn "$LOCAL_PATCH"; then
				rm -f "$LOCAL_PATCH"
				log "Rollback: the tracked local changes are back in place."
			else
				problems+=("The tracked local changes could not be applied again; they are kept in ${LOCAL_PATCH}.")
			fi
		fi
	fi

	log "Rollback: putting back vendor/, public/build/, public/bundles/ and .env.local.php."
	restore_snapshot || problems+=("The copies in ${ROLLBACK_DIR}/ could not all be put back.")

	log "Rollback: rebuilding the prod cache."
	# Whatever is there may have been compiled from the failed release.
	rm -rf var/cache/prod || true
	if ! php bin/console cache:clear --env=prod; then
		# Without a cache the next request builds a fresh one, if the restored
		# release can boot at all.
		rm -rf var/cache/prod || true
		problems+=("cache:clear failed for ${PREV_NAME}, so it is not confirmed that it runs. var/cache/prod was removed.")
	fi

	if [[ "$MIGRATE_STARTED" -eq 1 ]]; then
		migrations="$(new_migrations)"
		if [[ -n "$migrations" ]]; then
			flags+=(migrations)
			notes+=("Database migrations of ${TARGET} may have run and were NOT reverted: ${migrations}. The database was not restored and may no longer match ${PREV_NAME}: fix the cause and update again, or restore a database backup.")
			if [[ -n "$DB_BACKUP" ]]; then
				flags+=(backup)
			fi
			notes+=("${BACKUP_NOTE:-No database backup was made.}")
		fi
	fi

	for problem in ${notes[@]+"${notes[@]}"}; do
		warn "$problem"
	done

	if [[ "${#problems[@]}" -eq 0 ]]; then
		rm -rf "$ROLLBACK_DIR" || true
		warn "The update to ${TARGET} failed at step \"${failed_step}\" and was rolled back. Running $(current_version) again."
		result rolled_back "$failed_step" "$(IFS=,; printf '%s' "${flags[*]-}")" "${notes[*]-}"
		exit "$EXIT_ROLLED_BACK"
	fi

	warn "The update to ${TARGET} failed at step \"${failed_step}\" and the ROLLBACK IS INCOMPLETE:"
	for problem in "${problems[@]}"; do
		warn "  - ${problem}"
	done
	warn "The installation may not work until it is repaired. Copies of the previous vendor/, public/build/, public/bundles/ and .env.local.php that were not put back are in ${ROLLBACK_DIR}/."
	warn "To install a release again, run as the web user: bash Update.sh"
	result rollback_failed "$failed_step" "$(IFS=,; printf '%s' "${flags[*]-}")" "${problems[*]} ${notes[*]-}"
	exit "$EXIT_ROLLBACK_FAILED"
}

# The terminal or the web request that started the update is gone. Writing to
# it fails, or kills the script and every command it starts, so write to a
# file. PHP starts the script with SIGPIPE ignored: bash cannot trap it then,
# and emit comes here when a write fails.
detach_output() {
	[[ "$OUTPUT_DETACHED" -eq 0 ]] || return 0
	OUTPUT_DETACHED=1
	mkdir -p "$(dirname "$UPDATE_LOG")" 2>/dev/null || true
	exec >>"$UPDATE_LOG" 2>&1 || exec >/dev/null 2>&1
	emit 1 "--- $(date '+%Y-%m-%d %H:%M:%S') The terminal or web request that started the update went away; output continues here."
}

on_signal() {
	case "$1" in
		PIPE|HUP)
			# Carry on. A command that was killed by the same signal fails its
			# step, and that rolls the update back.
			detach_output
			return 0
			;;
	esac

	case "$PHASE" in
		install)
			roll_back "Interrupted (SIG$1)."
			;;
		rollback)
			warn "The rollback is running and is not interrupted."
			;;
		done)
			exit 130
			;;
		*)
			warn "Interrupted. Nothing was changed."
			result unchanged "$CURRENT_STEP" "" "The update was interrupted before it changed anything."
			exit 130
			;;
	esac
}

trap 'on_signal INT' INT
trap 'on_signal TERM' TERM
trap 'on_signal HUP' HUP
trap 'on_signal PIPE' PIPE

# Check, back up, install, and on failure roll back. Returns only when the
# release is installed.
perform_update() {
	local answer

	TARGET="$1"
	TARGET_SHA="$(git rev-parse "refs/tags/${TARGET}^{commit}")"
	PREV_SHA="$(git rev-parse HEAD)"
	PREV_BRANCH="$(git symbolic-ref -q --short HEAD || true)"
	PREV_NAME="$(current_version)"

	begin_step preflight 30 "Checking that this server can run ${TARGET}."
	preflight || stop_unchanged "$PREFLIGHT_SUMMARY"

	begin_step backup 35 "Backing up the database."
	if ! backup_database; then
		if [[ "$UNATTENDED" -eq 1 ]]; then
			stop_unchanged "The database could not be backed up, so the update did not start. ${BACKUP_FAILURE} To update without a backup, run on the server as the web user: UPDATE_WITHOUT_DB_BACKUP=1 bash Update.sh"
		fi
		warn "The database could not be backed up. ${BACKUP_FAILURE}"
		answer="$(prompt "Continue without a database backup? [y/N]: ")"
		if [[ "$answer" != "y" && "$answer" != "Y" ]]; then
			stop_unchanged "The database could not be backed up, so the update did not start. ${BACKUP_FAILURE}"
		fi
		BACKUP_NOTE="No database backup was made: the backup failed and the update was continued without it."
	fi

	log "Saving the installed release in ${ROLLBACK_DIR}/ for a rollback."
	take_snapshot || stop_unchanged "Could not copy the installed release to ${ROLLBACK_DIR}/ for a rollback. Check free disk space and the permissions of var/."

	PHASE=install
	if ! install_release; then
		roll_back "A step of the update failed."
	fi
	PHASE=done

	rm -rf "$ROLLBACK_DIR" || true
}

finish() {
	local installed flags=""

	installed="$(current_version)"
	[[ -z "$DB_BACKUP" ]] || flags="backup"
	log "Done. Running ${installed}."
	[[ -z "$BACKUP_NOTE" ]] || log "$BACKUP_NOTE"
	result updated done "$flags" "$installed"
}

run_unattended() {
	UNATTENDED=1

	if [[ -z "$VER" ]] || ! version_ok "$VER"; then
		echo "Invalid version." >&2
		exit 1
	fi

	if [[ "$(id -u)" -eq 0 ]]; then
		echo "Do not run as root. Use the web user, for example: sudo -u www-data -H bash $0 -v $VER" >&2
		exit 1
	fi

	setup_path
	# Before the first line goes to the log of the run that holds the lock.
	if ! acquire_lock; then
		CURRENT_STEP=requirements
		stop_locked
	fi
	start_journal "-v ${VER}"
	begin_step requirements 10 "Checking update requirements."
	need_cmds

	begin_step fetch 20 "Fetching tags from origin."
	fetch_tags || stop_unchanged "Could not fetch the tags from origin."

	if ! git rev-parse -q --verify "refs/tags/${VER}" >/dev/null; then
		stop_unchanged "Unknown tag: ${VER}"
	fi

	if is_prerelease "$VER"; then
		log "Warning: ${VER} is a pre-release."
	fi

	if [[ -n "$(git status --porcelain)" ]]; then
		log "Working tree has local changes. Tracked changes will be discarded. Untracked files such as .env.local are kept."
	fi

	perform_update "$VER"

	progress 100 done "Update completed."
	finish
}

run_interactive() {
	local tags=() releases=() prereleases=()
	local tag current head_sha default choice confirm_pre rebuild confirm

	echo "BikeLog update"
	echo "--------------"
	if [[ "$(id -u)" -eq 0 ]]; then
		echo "Do not run as root. Use the web user, for example: sudo -u www-data -H bash $0" >&2
		exit 1
	fi

	setup_path
	start_journal "interactive"
	need_cmds

	echo
	echo "Fetching tags from origin (working tree is not changed yet)..."
	fetch_tags || stop_unchanged "Could not fetch the tags from origin."

	mapfile -t tags < <(git tag -l --sort=-v:refname)
	if [[ ${#tags[@]} -eq 0 ]]; then
		echo "No tags found on origin. Tag a release before updating this server." >&2
		exit 1
	fi

	current="$(current_version)"
	head_sha="$(git rev-parse --short HEAD)"
	echo
	echo "Current checkout: ${current}  (${head_sha})"
	if [[ -n "$(git status --porcelain)" ]]; then
		echo "Working tree has local changes. A confirmed update will discard them (untracked files such as .env.local are kept)."
	fi

	for tag in "${tags[@]}"; do
		if is_prerelease "$tag"; then
			prereleases+=("$tag")
		else
			releases+=("$tag")
		fi
	done

	echo
	if [[ ${#releases[@]} -gt 0 ]]; then
		echo "Releases (production):"
		for tag in "${releases[@]}"; do
			if [[ "$tag" == "$current" ]]; then
				echo "  ${tag}  (current)"
			else
				echo "  ${tag}"
			fi
		done
	else
		echo "No production release tags (X.Y.Z) found."
	fi

	if [[ ${#prereleases[@]} -gt 0 ]]; then
		echo
		echo "Pre-releases (not for production unless you intend to test):"
		for tag in "${prereleases[@]}"; do
			if [[ "$tag" == "$current" ]]; then
				echo "  ${tag}  (current)"
			else
				echo "  ${tag}"
			fi
		done
	fi

	default=""
	if [[ ${#releases[@]} -gt 0 ]]; then
		default="${releases[0]}"
	fi

	echo
	echo "This server should normally track a release tag, not master and not an rc."
	if [[ -n "$default" ]]; then
		choice="$(prompt "Version to install [${default}] (tag name, or q to quit): ")"
		choice="${choice:-$default}"
	else
		choice="$(prompt "Version to install (tag name, or q to quit): ")"
	fi

	if [[ -z "$choice" || "$choice" == "q" || "$choice" == "Q" ]]; then
		echo "Aborted. Nothing was changed."
		exit 0
	fi

	if ! git rev-parse -q --verify "refs/tags/${choice}" >/dev/null; then
		echo "Unknown tag: ${choice}" >&2
		echo "Use one of the names listed above." >&2
		exit 1
	fi

	if is_prerelease "$choice"; then
		echo
		echo "Warning: ${choice} is a pre-release."
		confirm_pre="$(prompt "Install a pre-release on this server? [y/N]: ")"
		if [[ "${confirm_pre}" != "y" && "${confirm_pre}" != "Y" ]]; then
			echo "Aborted. Nothing was changed."
			exit 0
		fi
	fi

	if [[ "$choice" == "$current" ]]; then
		echo
		echo "Already on ${choice}."
		rebuild="$(prompt "Re-run install, assets, migrations, and cache anyway? [y/N]: ")"
		if [[ "${rebuild}" != "y" && "${rebuild}" != "Y" ]]; then
			echo "Aborted. Nothing was changed."
			exit 0
		fi
		SKIP_CHECKOUT=1
	else
		echo
		echo "Will discard tracked local changes and check out tag ${choice}."
		confirm="$(prompt "Proceed? [y/N]: ")"
		if [[ "${confirm}" != "y" && "${confirm}" != "Y" ]]; then
			echo "Aborted. Nothing was changed."
			exit 0
		fi
	fi

	# Taken only now: the questions above may wait for an answer for hours.
	acquire_lock || stop_locked

	echo
	echo "Installing ${choice}..."
	perform_update "$choice"

	echo
	finish
}

# Run from functions only, and leave on the line that calls them: the checkout
# replaces this file while bash is still reading it.
if [[ -n "$VER" ]]; then run_unattended; else run_interactive; fi; exit 0
