# CAFeVDB Members App

A Nextcloud app giving the members of a project-based orchestra
read-only access to a selected subset of their own data stored in the
orchestra's [CAFeVDB](https://github.com/rotdrop/cafevdb) database.

## Background

CAFeVDB is an orchestra-management app for orchestras which work
project by project (there are no weekly rehearsals). Its use is
restricted to the management board of the orchestra.

This app is the counterpart for the club members. After logging in,
each member can see, but not change:

- their contact information,
- their project participation,
- their instrument insurances,
- authorized files from CAFeVDB's database-backed storages.

Database-backed files initially appear in a movable top-level folder in the
member's Files area, named `orchestra-name-documents` using the orchestra name
configured in CafeVDB, or `orchestra-documents` if no name is available. The
name is translated using the orchestra's configured language and converted to
kebab-case. The initial path is saved, so later name or language changes do not
move it. If that name is already in use, a number is appended to find an
available name. Project participant storage roots are presented as
`YEAR/PROJECT_NAME/` for temporary projects and `PROJECT_NAME/` for permanent
projects beneath the mount. The year comes from the project record, not its
name. Other database storage identifiers retain their hierarchy beneath the
mount. The view is read-only and uses the personalized database views to limit
entries to those authorized for the logged-in member. A user-moved mount keeps
its saved path.
Generated folder labels, such as `Projects` and `Finance`, are translatable
through the Members catalogue using the orchestra's configured language.
Project names, database directory-entry names, and saved mount paths are not
translated.

After this layout changes, authenticated scans remove the old `Projects/`
paths and discover the new ones. Cached file IDs and links to the old project
paths may therefore change.

While authenticated, database-storage sources are cached for the lifetime of a
storage instance and refreshed whenever Nextcloud checks a directory for
changes. This keeps repeated metadata lookups from re-querying the full
personalized storage view while allowing cached folders to reflect added or
removed authorized sources even when their timestamps do not change.

When a user opens an authenticated Nextcloud page, the browser also requests a
recursive scan of that user's database mount, including a mount moved to another
path. Each project subfolder is scanned in its own transaction, rather than
holding one transaction open for the entire mount. Other authorized source
roots use the same strategy; virtual parent folders are reconciled separately.
Completed subtrees remain cached if a later subtree fails, and the next attempt
retries the scan. Successful scans are limited to one every ten minutes per user and
concurrent requests are serialized. Failed or unavailable scans are retried.
File locking must be enabled for this automatic scan. WebDAV-only clients do
not trigger it, although directory listings are still checked when accessed.

When a user's authorization credentials are unavailable (for example during
cron scans), an already registered mount is retained as unavailable. Nextcloud's
standard scanner skips this placeholder: the existing mount/root/storage IDs
and file-cache rows, including file IDs used by links in Markdown, are preserved.
Cached directories and file contents are not exposed offline, and the mount
cannot be moved in that state. Its previously saved path is retained verbatim,
without regenerating localized directory names.

Authenticated access reconnects the real storage to the same cache. A missing
row-access token during authenticated setup intentionally removes the mount;
temporary decryption or database failures retain the unavailable placeholder.
No placeholder is created for a user without a previous mount. Incomplete cache
entries remain incomplete until authenticated scanning resumes, so Nextcloud's
background job may continue reporting that the user has unscanned files.

This preservation-only approach does not reconstruct or refresh the filesystem
offline. The companion app's related discussion is tracked in
[cafevdb#123](https://github.com/Camerata-Academica-Freibug-e-V/cafevdb/issues/123);
its provider would need its own integration before retiring the server workaround.

## Relation to CAFeVDB

The members app is a separate app with its own copy of the required
entities and types. CAFeVDB is **not** needed to install, build or test
this app, and the PHPUnit suite runs without it.

For actual use, however, CAFeVDB is required: it populates and
maintains the data shown by this app. At runtime the members app
obtains encryption keys, translations and project events (e.g. project
creation and deletion, used to maintain per-project groups and
folders) from CAFeVDB through small interfaces and adapters which are
resolved lazily. Without CAFeVDB installed on the same Nextcloud
instance the members app can be installed, but it is of no use.

## Personalized views connection

Enable/regenerate the personalized views in CafeVDB. New installations use
**Use CafeVDB views database** in Members admin settings by default. Members reads
CafeVDB's versioned, non-secret `cloudConnectorDescriptor` on each request:
the effective database, expected MariaDB account, personalized-view enablement
and configuration revision. This does not copy passwords or overwrite settings.
Existing non-empty Members database names remain explicit overrides; disable
inheritance to edit an override, or enable it to follow CafeVDB without erasing
the old value. No setting is automatically written back to CafeVDB.

Admin settings show the effective and producer database names, expected and
authenticated MariaDB accounts (`CURRENT_USER()`), and configuration/access
warnings. **Check connector configuration** refreshes these diagnostics.
The account host is an authentication identity, not the database server address.
When the connection fails, account comparison is explicitly unverified.
Older, disabled or unavailable CafeVDB versions retain the existing Members
database setting with a warning. With no usable database, configuration is
reported as incomplete. Open CafeVDB sharing settings once after upgrading to
initialize its descriptor. A changed descriptor is used on subsequent requests;
already-open connections are not migrated, and CafeVDB still removes old views
when changing schemas, so coordinate database switches.

Configure the views account and password in CafeVDB. When CafeVDB has separate
cloud connector credentials configured, Members reads the encrypted credentials
and uses their MariaDB endpoint (including port or socket), username and password.
This also works when Nextcloud uses PostgreSQL, SQLite, or another server.
Changing or resetting the endpoint in CafeVDB changes the connection used by
Members on subsequent requests.

If upgrading from a version that stored a Members-local password, it remains a
fallback only until CafeVDB manages or resets the account. Producer credentials
always take precedence. Resetting the account in CafeVDB uses Nextcloud's
credentials and does not reactivate an old Members-local password.

Without those credentials or a legacy Members-local password, Members uses Nextcloud's
`dbhost`, `dbuser` and `dbpassword` as before; that account must be able to
access the views on the MariaDB server. Invalid or unreadable configured
credentials are not silently replaced with the Nextcloud credentials. The
connector account needs the appropriate privileges on the personalized views.

After configuration, run `php occ cafevdbmembers:views:check` from the
Nextcloud directory. The command checks the connection and queries
`PersonalizedMusiciansView` without requiring a member login; a failure points
to the connection settings or view privileges. It does not check every view or
verify that a member's row-access token is valid.
Unexpected check failures log exception types and source locations in the
Nextcloud log, without exception messages or trace arguments. Connection setup
errors are sanitized because underlying exceptions can contain credentials.

## Development

Clone with `git clone --recurse-submodules`, or initialize the pinned build
helpers in an existing checkout with `git submodule update --init --recursive`.
`dev-scripts/lib` is a submodule of `rotdrop/nextcloud-app-build-system`;
update its pinned commit in this repository when adopting upstream changes.

The Makefile requires PHP, Composer, npm and `xpath` (provided by
`libxml-xpath-perl` on Debian/Ubuntu). PHP dependencies are installed with:

```
make composer
make shared-vendor-bin
```

The PHPUnit workflow runs the server suite with Nextcloud backed by SQLite,
MariaDB, and PostgreSQL. The app's fixture databases use a separate temporary
MariaDB server in all three jobs.

`rotdrop/nextcloud-app-toolkit` is installed with the wrapped Composer
dependencies and scoped into `OCA\CAFeVDBMembers\Wrapped` in `vendor-wrapped/`.
Both `vendor/` and `vendor-wrapped/` are required at runtime and included in
release archives. The unscoped dependencies in `build/vendor-wrapped/` are
build inputs, not runtime files. `make distclean` removes both vendor trees.

Run the frontend unit tests independently of Nextcloud with Node.js 24:

```sh
npm ci
npm test
```

`make ts-types-files` uses `rotdrop/php-to-typescript` from the shared, locked
build-system environment installed under `build/vendor-bin/php-to-typescript/`
(`make shared-vendor-bin` installs all shared tools). Toolkit modules are generated
under `build/ts-types/php-modules/Wrapped/OCA/RotDrop/Toolkit/`.
Entity metadata generation uses the MariaDB platform selected by
`serverVersion=11.7.0-MariaDB`, without opening an application database
connection. It still requires an installed Nextcloud instance for the console
bootstrap, but does not change its database settings or require a running
MySQL/MariaDB server.

Member views load entities through the OCS `v1/entities/{entityName}/{depth}`
API and the toolkit's entity repository client. `src/services/member-data.ts`
adapts the entity associations to the member/registration store, expanding
only the required branches. The repository serializer excludes `File` and its
subclasses and `ProjectPayment` from association traversal, leaving references
without fetching file-data collections or following payments to non-exported
participant field data. Member views do not expand payment references.
Explicitly requested file, file-data, or payment roots remain serializable;
collection iteration can still load associated metadata.
The connector's `PersonalizedFileDataView` must expose the migrated FileData
surrogate `id`; refresh existing connector views after the CafeVDB migration.
The API requires a row-access token; database views continue to restrict
results to the logged-in member. Supporting documents are downloaded separately
through `/download/member/{optionKey}`.
Recryption requests use the CafeVDB OpenAPI specification pinned at commit
`37a2b99344ec974b0a684c79100846145079a91e` in `openapi/cafevdb.json`.
To update its generated types after replacing the specification, run
`npm ci --prefix tools/cafevdb-openapi` and
`npm --prefix tools/cafevdb-openapi run generate`; use `run check` to verify
they are current. Deploy with a CafeVDB version containing that contract.
After generating the TypeScript modules and installing npm dependencies,
`npm run test:member-data` exercises the OCS response hydration and member view
models with Node's built-in test runner.
`npm run test:build-config` verifies that Vite uses the app's TypeScript
configuration even inside a Nextcloud checkout without server npm dependencies.

Run `make l10n-sources` before updating POT files and commit the generated
catalogues in `l10n-sources/`. `toolkit-strings.php` exposes the Composer
toolkit's strings to the translation tool, which cannot scan vendor trees.
`vue-components-strings.js` exposes the installed Vue components package's
strings. Neither catalogue is executed, and `l10n-sources/` is excluded from
release archives.

The server tests run inside a Nextcloud checkout; see
`.github/workflows/phpunit.yml` for the setup. CI also builds the frontend
with Node.js 24, runs the frontend tests independently, and checks
`make realclean` through the shared build-system workflow.

The shared CI archive build runs `.github/scripts/verify-build.sh` once after
building the app. It checks the archive contents, toolkit build and translation
catalogue, generated TypeScript module, and Vite configuration isolation.
After a full `make appstore APPSTORE_SIGN=0` build, the checks can also be run
locally with the archive path:

```sh
APP_ID=cafevdbmembers ARCHIVE="$PWD/path/to/archive.tar.gz" bash .github/scripts/verify-build.sh
```
