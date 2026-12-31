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

## Updates

Production installs should be git clones with `origin` reaching GitHub. Tagging a SemVer release (`X.Y.Z` or `X.Y.Z-rc.N`) runs CI and creates a GitHub Release. Admins can check and apply updates from **Administrator → Updates**, which force-checkouts the selected tag, reinstalls PHP/JS dependencies, runs migrations, and clears the cache via `Update.sh`. The web user needs `git`, `php`, `composer`, `npm`, and `node` on `PATH`.

Keep production settings in `.env.local` (untracked). A force-checkout resets tracked files such as `.env`.
