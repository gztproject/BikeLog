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

A new install has no users. Make the first administrator on the server, and every other account in the app:

```bash
php bin/console app:create-admin
```

It asks for a name, an email address and a password. It also helps when no administrator can sign in any more.

A change to an entity mapping needs a migration in `src/Migrations`. CI builds an empty PostgreSQL and MariaDB database from the migrations and fails when the result differs from the mappings (`doctrine:schema:validate`). The first migration, `Version00000000000000`, is a snapshot of the tables as of release 0.0.15 and is never edited.

`Scripts/PopulateDB.sh` drops the development database, rebuilds it this way and loads the sample data.

## Parts, tasks and service plans

There is one list of parts and tasks for all models, kept under **Administration → Parts and tasks**. A service plan only says how often a task is due: every N km, every N months, or both, in which case it is due at whichever comes first.

- **Models** (**Administration → Vehicle models**) are what users choose from for their vehicles. An administrator adds the ones that are missing, also from the form for a new vehicle.
- **Model plans** (**Administration → Service plans**) apply to every vehicle of the model. A new model starts empty, from a template (a motorcycle with chain, belt or shaft drive, or a car) or from a copy of another model's plan. Template intervals are typical values, not the manufacturer's: check them against the owner's manual.
- **A vehicle** follows its model's plan. Its owner can change an interval for that vehicle, switch off a task it does not have, or add tasks of its own. A vehicle without a model has no plan and works as a fuel log.

A service can also have jobs that are in no plan. Each job can have a note (brand, size, side), and what is no task at all is written down in its own words, with its own cost. Such a job is not followed: to have it come round regularly, make it a task. Tasks that were done on a vehicle without being in its plan are offered on its plan page, with the average distance between them so far as the interval.

Updating turns jobs recorded under a hand-made task called "Miscellaneous" (or "Razno", "Other") into jobs called by their note, and removes that task unless a plan or a job without a note still uses it. This cannot be undone by a migration either.

The standard parts and tasks live in `src/Catalogue/catalogue.yaml`, with their Slovenian names. **Add standard parts and tasks** on the catalogue page adds the ones an install does not have yet and never renames or removes anything. Entries are matched by their key in that file, so do not rename a key once it has been released.

Updating from 0.0.15 or older moves the existing parts, tasks and service intervals into this model and merges the per-model copies of each task into one. The move cannot be undone by a migration, so back up the database before that update.

## Refuelling

The form is meant to be filled in at the pump: odometer, litres, price. It works out the consumption as you type, measured from one full tank to the next.

**Somebody filled before you** is for a pump that keeps counting when the next vehicle takes over. Enter what it showed when your turn came and what it shows at the end; your litres and your part of the price are worked out and only those are saved.

**Several vehicles at one pump**, up to four, are entered together with **Another vehicle at this pump**: for each its odometer or the distance since its last refuelling, and what the pump shows after it, and the price once, at the end. The arrows next to a name change the order in which they are filled; what the pump showed stays in its place. The next refuelling begins with the same vehicles in the same order, and those that nothing is entered for are left out. Opened from a vehicle, the form is about that one only. Each of your vehicles gets a refuelling of its own with its part of the fuel and of the price. Somebody else's vehicle can be among them, with or without a name. When a reading was wrong, **Correct together** on one of these refuellings corrects all of them.

**Codes for the others.** When somebody else's vehicle was at the pump, a page with a QR code for each of them opens after saving, and later from that refuelling. They read their own with the camera of their phone, or get it as a link; BikeLog opens with their share filled in and they enter their odometer. They need an account on the same install. All a code says is in the part of the link after `#`, which browsers do not send to the server, and a code that is read twice is recorded once.

**Photos now, figures later.** **Photo** in the form takes photos of the odometer and of the pump in its place, or picks them from the gallery, so that nobody has to type at the pump. The time and the place are noted, and for photos from the gallery they are read from the photo when it has them; phones often leave the place out. The refuelling then waits on the page **Waiting for you**, and its figures are typed in below the photos, for several vehicles as well. Until then it is not in the consumption and the costs, and the refuelling after it cannot be measured; both are put right once the figures are there. The photos are deleted at that moment, unless **Keep the photos** is ticked. The files are in `data/pump-photos`, which the web server does not serve, and only the one who took them can open them. They are made smaller before they are sent, to well below 1 MB each.

**Another currency** is chosen by touching the € next to the price. The refuelling counts at once for litres, odometer and consumption. What it came to in euros can be entered with it or later, on the page **Waiting for you** that Home leads to; until then the costs leave it out and say so. The euros of the last refuelling in the same currency are used to suggest the next ones, and no exchange rate is asked for anywhere. The form stays in the currency of the last refuelling for a week. Currencies that were used before are at the top of the list, the latest first, and the others follow by the alphabet.

## Reminders and what is due

A reminder is for what a service plan does not cover: registration, the technical inspection, insurance, a vignette. It belongs to one vehicle and is due on a date, at an odometer reading, or at whichever of the two comes first. It can repeat every N months or years, and it warns a chosen number of days ahead (500 km ahead for an odometer reading).

Marking a reminder done records the day and the cost, which counts towards the costs of the vehicle, and moves it to its next date. The next date stays on the same day of the year however early or late it was done, and can be changed. Without a next date the reminder is finished.

The home page and each vehicle's page show one list of what is due: the tasks of the service plan and the reminders together, the most urgent first. For a task that is due by distance only, the date is estimated from the distance the vehicle covered in the past year; a vehicle with less than 30 days of history gets no estimate. Odometer readings come from fuel and maintenance entries, so distance-based items are only as current as the last entry.

## Email reminders and overviews

Each user chooses what to get under their name, **Email notifications**. Everything is off until the user switches it on.

- **Reminders:** one email when something becomes due soon and one when it becomes overdue, for the tasks of a service plan and for reminders alike. Once the item is done, its next cycle is announced the same way.
- **Monthly overview:** in the first seven days of a month, about the month before: distance, fuel, consumption and costs per vehicle, what needs attention and what comes next.
- **Yearly overview:** in January, the same for the year before.

A month or year in which nothing was recorded gets no overview. Each email is written in the language its reader chose on that page.

The server needs three settings in `.env.local` and one cron line:

```
MAILER_DSN=smtp://user:password@mail.example.com:587
MAILER_FROM="BikeLog <bikelog@example.com>"
DEFAULT_URI=https://bikelog.example.com
```

```
15 6 * * * cd /var/www/bikelog && php bin/console app:notifications:send --env=prod
```

`DEFAULT_URI` is the address of this BikeLog; the links in the emails start with it. If the install keeps its settings in `.env.local.php`, run `composer dump-env prod` after changing `.env.local`. Until `MAILER_DSN` is set, the command sends nothing and says so, and the settings page tells users that email is not set up.

To check the setup, press **Send a test email** on the Email notifications page: it goes to your own address, and an administrator also sees what the mail server answered. Or send one from a shell, and see what today's run would send:

```
php bin/console app:notifications:send --env=prod --test=<username>
php bin/console app:notifications:send --env=prod --dry-run
```

What was sent is recorded, so running the command more than once a day sends nothing twice, and a message that could not be sent is tried again on the next run. What is due by distance is only as fresh as the last odometer entry.

## Invitations by email

There is no open sign-up. Somebody new gets an account from an administrator, or through an invitation sent to their email address. Invitations need the email settings above, but not the cron line.

- **An administrator** invites a new user on the Users page. Only the address is needed: the new user chooses their own username and password.
- **A workshop** invites a client on its page. A client who has an account signs in and chooses which vehicles to share. One who does not can make an account first and is then on the workshop's list, with nothing shared yet.

An account made through an invitation is always that of an ordinary user, with the address the invitation was sent to. Because any user can add a workshop, any user can bring in new ones this way.

The link in the email works once and for 14 days. Until it is used, the invitation is listed where it was sent from, to send again (the earlier link then stops working) or to withdraw. A user can send 20 invitations a day; an administrator has no limit. The database keeps only a hash of the link. When `DEFAULT_URI` is still `http://localhost`, the link starts with the address in the browser of whoever sends the invitation.

## Forgotten passwords

Everybody chooses their own password; nobody else sees it, administrators included.

- **Forgot your password?** on the sign-in page takes a username or an email address and sends a link to the address of the account. The link works once and for an hour. The page says the same whether there is such an account or not. An address with several accounts gets a link for each. An account is sent at most 3 links an hour, and 10 requests an hour are taken from one IP address.
- **An administrator** opens the user's page under **Administration → Users** and either has a link sent or makes one to pass on, for example when email is not set up. It works once and for a day.

The old password works until the new one is chosen. The new one signs out all other devices. Nothing about the links is stored: they are signed with `APP_SECRET`, and stop working when the password, username or email address of the account changes.

The form on the sign-in page needs the email settings above, and `DEFAULT_URI` has to be the address of this BikeLog. Until then the page tells people to ask an administrator. When no administrator can sign in, `php bin/console app:create-admin --env=prod` on the server makes another one, who can then make a link for the first.

## Service book, CSV files and receipts

**Service book** (on a vehicle's Services and Details pages) is its whole history on one page, to print or to save as a PDF, for example for a buyer. Costs, refuellings and receipts are left out until they are ticked. What the vehicle was bought for, the notes on reminders and the name of the owner are never in it.

**CSV files** are on a vehicle's Details page. Refuellings and services are exported to a file each: UTF-8, semicolons, decimal commas and days as `31. 12. 2026`, which Excel in Slovenian opens as it is. Reminders are not exported. The same files can be imported:

- The columns are recognised by their names, in Slovenian or English and in any order. Commas or tabs, decimal points, `2026-12-31` and the Windows encoding are read too. A day like `1/2/2026` is not, because it can mean two things.
- The import first shows what would be added and what is wrong with the other rows. Nothing is saved until that is confirmed, and then it is all or nothing.
- What is recorded already for the same day and odometer reading is left as it is, so a file can be corrected and imported again.
- Tasks and workshops are matched by name. For a task that is not on the list, choose which one it is, or keep it as a job in its own words. A service without a workshop was done at home; for a workshop that is not on the list, choose one or leave it at home, and the name stays in the comment.

**Receipts** (photos or PDF files) are kept with a service. The files are in `data/receipts`, which the web server does not serve. Only the owner of the vehicle can open them, and the workshop that recorded the service while the vehicle is shared with it. The web user has to be able to write to the project folder or to `data/`. Large photos are made smaller in the browser before they are sent; for larger PDF files raise `upload_max_filesize` (2 MB unless it is set) and `post_max_size` in `php.ini`. The app takes up to 8 MB a file.

A full backup is the database together with `data/` and `public/uploads/`. The dump that an update makes is the database only.

## Workshops and the shared service book

A service without a workshop was done at home, so nobody has to add a workshop to record one. For services done elsewhere, such as at a mechanic or a tyre shop, every user can add workshops under *Workshops* in the menu under their name.

Whoever runs a workshop can keep the service books of its clients' vehicles:

1. The workshop invites a client by email from its page, or makes a link there and sends it some other way.
2. The client opens it, signs in and ticks the vehicles to share. Nothing is ticked beforehand, and being on a workshop's list from earlier shares nothing.
3. The workshop sees the services, the service plan, the model, year, VIN and odometer, and the name of the owner. It records services with their prices and receipts.

It does not see the prices and receipts of services it did not record, refuellings, reminders or anything about the purchase. It can correct and delete only what it recorded. The owner can change everything, and the book then says that the owner changed it. Either side can end the sharing at any time; what was recorded stays in the book.

The owner of the workshop is the only one who acts for it, and the client is not notified of a new entry.

## On a phone

BikeLog can be installed from the browser as an app. Each user finds the steps for Android and iPhone under their name, **On your phone**. It needs HTTPS, as every browser only installs pages from a secure address.

- **Refuelling shortcuts:** on Android, holding the icon of the app lists the vehicles, and each can be dragged onto the home screen as an icon of its own. Chrome lists three; with more vehicles those are the three refuelled most often in the past year. On an iPhone, the refuelling form of a vehicle is added to the home screen from Safari and gets that vehicle's name and colour. Neither phone lets a web app add a widget.
- **Staying signed in:** with **Stay signed in on this device**, which starts ticked on a phone, a device stays signed in until it has not been used for a year. Changing the password signs out every device. So does changing `APP_SECRET`.
- **Without a connection** a refuelling can still be entered. It is saved in the browser of the device first and sent from there, so a weak signal loses nothing either. Chrome on Android also sends it while the app is closed; other browsers when BikeLog is opened again. What does not fit what is recorded by then waits on the page **Waiting for you**, with the reason. Any other form that is saved without a signal stays on the screen, to be saved again later.
- **What is kept on the device** for that: the form of a refuelling, with the names of the vehicles and their latest readings and of who was at the pump the last time, and the refuellings that were not sent yet. It needs HTTPS and one visit with a connection. Signing out deletes it, and asks first when something was not sent.

`/manifest` tells the phone what the app is called and which vehicles it has; it is different for each user, so a proxy must not cache it. `public/sw.js`, `public/outbox.js` and `public/offline.html` are served as they are. The icons in `public/img/app/` are drawn by `Scripts/MakeAppIcons.sh`.

## Updates

Production installs should be git clones with `origin` reaching GitHub. Tagging a SemVer release (`X.Y.Z` or `X.Y.Z-rc.N`) runs CI and creates a GitHub Release. Admins can check and apply updates from **Administration → Updates**, which force-checkouts the selected tag, reinstalls PHP/JS dependencies, runs migrations, and clears the cache via `Update.sh`. The web user needs `git`, `php`, `composer`, `npm`, and `node` on `PATH`.

Keep production settings in `.env.local` (untracked). A force-checkout resets tracked files such as `.env`.

A failed update leaves the server on the release it was running:

- Only one update runs at a time, whether it was started from the page or from a shell.
- Before any file changes, `Update.sh` checks that the server can run the release: PHP version and extensions, and a Composer dry run. A failed check changes nothing.
- The database is dumped to `var/update-backups/` first when `mariadb-dump`, `mysqldump` or `pg_dump` is installed for the configured database. The files are readable by the web user only and the newest three are kept. Without a dump tool the update says so and carries on; a dump that fails stops the update before it starts (`UPDATE_WITHOUT_DB_BACKUP=1 bash Update.sh` skips the dump).
- If a step after the checkout fails, the previous commit, `vendor/`, `public/build/`, `public/bundles/` and `.env.local.php` are put back. Migrations that already ran are not reverted and the database is not restored; the output names them and the dump.
- The output is also written to `var/log/update.log`, and the update carries on when the page or terminal that started it goes away.

The update that first brings these checks to a server is still run by the `Update.sh` of the release installed before it.
