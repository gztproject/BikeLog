# BikeLog

[![CI](https://github.com/gztproject/BikeLog/actions/workflows/php.yml/badge.svg)](https://github.com/gztproject/BikeLog/actions/workflows/php.yml)

A web based motorcycle maintenance logging software

## Database

The tables are created and changed by migrations only:

```bash
php bin/console doctrine:database:create
php bin/console doctrine:migrations:migrate
```

On an empty database this creates everything; on an existing install it applies what is new. Do not use `doctrine:schema:update`, because the updater only runs migrations and an install changed by hand drifts away from the others.

A change to an entity mapping needs a migration in `src/Migrations`. CI builds an empty PostgreSQL and MariaDB database from the migrations and fails when the result differs from the mappings (`doctrine:schema:validate`). The first migration, `Version00000000000000`, is a snapshot of the tables as of release 0.0.15 and is never edited.

`Scripts/PopulateDB.sh` drops the development database, rebuilds it this way and loads the sample data.

## Parts, tasks and service plans

There is one list of parts and tasks for all models, kept under **Administrator → Parts and tasks**. A service plan only says how often a task is due: every N km, every N months, or both, in which case it is due at whichever comes first.

- **Model plans** (**Administrator → Service plans**) apply to every vehicle of the model. A new model starts empty, from a template (chain, belt or shaft drive) or from a copy of another model's plan. Template intervals are typical values, not the manufacturer's: check them against the owner's manual.
- **A vehicle** follows its model's plan. Its owner can change an interval for that vehicle, switch off a task it does not have, or add tasks of its own. A vehicle without a model has no plan and works as a fuel log.

The standard parts and tasks live in `src/Catalogue/catalogue.yaml`, with their Slovenian names. **Add standard parts and tasks** on the catalogue page adds the ones an install does not have yet and never renames or removes anything. Entries are matched by their key in that file, so do not rename a key once it has been released.

Updating from 0.0.15 or older moves the existing parts, tasks and service intervals into this model and merges the per-model copies of each task into one. The move cannot be undone by a migration, so back up the database before that update.

## Reminders and what is due

A reminder is for what a service plan does not cover: registration, the technical inspection, insurance, a vignette. It belongs to one vehicle and is due on a date, at an odometer reading, or at whichever of the two comes first. It can repeat every N months or years, and it warns a chosen number of days ahead (500 km ahead for an odometer reading).

Marking a reminder done records the day and the cost, which counts towards the costs of the vehicle, and moves it to its next date. The next date stays on the same day of the year however early or late it was done, and can be changed. Without a next date the reminder is finished.

The home page and each vehicle's page show one list of what is due: the tasks of the service plan and the reminders together, the most urgent first. For a task that is due by distance only, the date is estimated from the distance the vehicle covered in the past year; a vehicle with less than 30 days of history gets no estimate. Odometer readings come from fuel and maintenance entries, so distance-based items are only as current as the last entry.

## Updates

Production installs should be git clones with `origin` reaching GitHub. Tagging a SemVer release (`X.Y.Z` or `X.Y.Z-rc.N`) runs CI and creates a GitHub Release. Admins can check and apply updates from **Administrator → Updates**, which force-checkouts the selected tag, reinstalls PHP/JS dependencies, runs migrations, and clears the cache via `Update.sh`. The web user needs `git`, `php`, `composer`, `npm`, and `node` on `PATH`.

Keep production settings in `.env.local` (untracked). A force-checkout resets tracked files such as `.env`.

A failed update leaves the server on the release it was running:

- Only one update runs at a time, whether it was started from the page or from a shell.
- Before any file changes, `Update.sh` checks that the server can run the release: PHP version and extensions, and a Composer dry run. A failed check changes nothing.
- The database is dumped to `var/update-backups/` first when `mariadb-dump`, `mysqldump` or `pg_dump` is installed for the configured database. The files are readable by the web user only and the newest three are kept. Without a dump tool the update says so and carries on; a dump that fails stops the update before it starts (`UPDATE_WITHOUT_DB_BACKUP=1 bash Update.sh` skips the dump).
- If a step after the checkout fails, the previous commit, `vendor/`, `public/build/`, `public/bundles/` and `.env.local.php` are put back. Migrations that already ran are not reverted and the database is not restored; the output names them and the dump.
- The output is also written to `var/log/update.log`, and the update carries on when the page or terminal that started it goes away.

The update that first brings these checks to a server is still run by the `Update.sh` of the release installed before it.
