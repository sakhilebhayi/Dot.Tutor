#!/bin/bash
# The remote half of deploy.yml's "Deploy the code" step. The workflow streams this file over ssh (bash -s) from the
# runner's checkout of the exact commit CI tested, so it is pinned like the rest of the release. It lives in a file
# because GitHub refuses to start a workflow whose run block holds expressions and exceeds 21,000 characters.
# Inputs arrive as environment variables on the ssh command line.
set -euo pipefail
cd "$DEPLOY_PATH"
PHP=php
DOCROOT="$(dirname "$DEPLOY_PATH")"
APPDIR="$(basename "$DEPLOY_PATH")"
STAMP="$(date -u +%Y%m%dT%H%M%SZ)"
# An explicit refspec: a checkout made with --single-branch only maps its own branch, and
# `git fetch origin <branch>` alone would then leave origin/<branch> unresolved.
REFSPEC="+refs/heads/$BRANCH:refs/remotes/origin/$BRANCH"

[ -f .env ] || { echo "::error::$DEPLOY_PATH has no .env. This pipeline updates a LIVE install; a first install needs its own bootstrap."; exit 1; }
[ -d public/build.incoming ] || { echo "::error::the staged frontend (public/build.incoming) is missing -- the upload step did not run."; exit 1; }

# ---- rollback copy, outside every web root; the newest three are kept
BACKUP="$HOME/dot-tutor-$MODE-$STAMP.tgz"
tar czf "$BACKUP" --exclude=./vendor --exclude=./node_modules --exclude=./storage/logs --exclude=./public/build --exclude=./public/build.incoming .
chmod 600 "$BACKUP"
ls -1t "$HOME"/dot-tutor-*.tgz | tail -n +4 | xargs -r rm -f
echo "== Rollback copy: $BACKUP ($(du -h "$BACKUP" | cut -f1))  [restore: stop writes, tar xzf it over $DEPLOY_PATH]"

# ---- database copy, BEFORE maintenance mode and before any migration
# The tar above holds a SQLite file only when it lives inside the app folder, and never a PostgreSQL database.
# R-47 extends tutor_profiles, tutor_sessions, session_ratings and subjects in place and backfills money columns
# (scripts/ops/upgrade-rehearsal.sh proves it on a populated database), so a restore point is taken here from the
# credentials in the host .env. A failure here leaves the live site on the previous release.
envval() { { grep -E "^$1=" .env || true; } | tail -1 | cut -d= -f2- | sed -e 's/^"//' -e 's/"$//' -e "s/^'//" -e "s/'$//"; }
DBC="$(envval DB_CONNECTION)"
DBDUMP=""
if [ "$SKIP_DB_DUMP" = "yes" ]; then
  echo "::warning::skip_db_dump=skip: NO database copy was taken by this run. Make sure you have your own."
elif [ "$DBC" = "pgsql" ]; then
  command -v pg_dump >/dev/null 2>&1 || { echo "::error::pg_dump is not installed for this account, so no database restore point can be taken. Take your own dump, then run again with skip_db_dump=skip. The live site is untouched."; exit 1; }
  DBDUMP="$HOME/dot-tutor-db-$MODE-$STAMP.dump"
  if ! PGPASSWORD="$(envval DB_PASSWORD)" pg_dump --format=custom --no-owner --file="$DBDUMP" \
       --host="$(envval DB_HOST)" --port="$(envval DB_PORT)" --username="$(envval DB_USERNAME)" "$(envval DB_DATABASE)"; then
    rm -f "$DBDUMP"
    echo "::error::pg_dump failed (see above), so no database restore point exists. The live site is untouched. Fix the cause, or take your own dump and run again with skip_db_dump=skip."; exit 1
  fi
  echo "== Database restore point: $DBDUMP ($(du -h "$DBDUMP" | cut -f1))  [restore: pg_restore --clean --if-exists --no-owner -d <database> <file>]"
elif [ "$DBC" = "mysql" ] || [ "$DBC" = "mariadb" ]; then
  # MariaDB: the server's own dump, made with the script of the release being installed, read back to the end and
  # checked for every table. The workflow ships that script beside this one (MARIADB_COPY, base64).
  [ -n "${MARIADB_COPY:-}" ] || { echo "::error::the MariaDB copy script did not arrive with this deploy, so no database restore point can be taken. The live site is untouched."; exit 1; }
  DBDUMP="$HOME/dot-tutor-db-$MODE-$STAMP.sql.gz"
  if ! ( umask 077; printf '%s' "$MARIADB_COPY" | base64 -d | DEPLOY_PATH="$DEPLOY_PATH" OUT="$DBDUMP" $PHP ); then
    rm -f "$DBDUMP"
    echo "::error::The MariaDB copy failed (see above), so no database restore point exists. The live site is untouched. Fix the cause, or take your own dump and run again with skip_db_dump=skip."; exit 1
  fi
  echo "== Database restore point: $DBDUMP ($(du -h "$DBDUMP" | cut -f1)), every table read back  [restore: php artisan down, gunzip -c <file> | mariadb <database>, php artisan up]"
elif [ "$DBC" = "sqlite" ]; then
  SQLITE_FILE="$(envval DB_DATABASE)"
  [ -n "$SQLITE_FILE" ] || SQLITE_FILE="database/database.sqlite"
  case "$SQLITE_FILE" in /*) ;; *) SQLITE_FILE="$DEPLOY_PATH/$SQLITE_FILE" ;; esac
  [ -f "$SQLITE_FILE" ] || { echo "::error::DB_CONNECTION=sqlite but $SQLITE_FILE does not exist. The live site is untouched."; exit 1; }
  DBDUMP="$HOME/dot-tutor-db-$MODE-$STAMP.sqlite"
  # The online backup API copies a consistent snapshot while the site keeps writing (a plain cp of a busy
  # SQLite file, or of its -wal sidecar, can be torn). The PHP the app already runs on does it.
  if ! $PHP -r '$s = new SQLite3($argv[1], SQLITE3_OPEN_READONLY); $s->busyTimeout(10000); $d = new SQLite3($argv[2]); if (! $s->backup($d)) { exit(1); } $ok = $d->querySingle("PRAGMA integrity_check"); exit($ok === "ok" ? 0 : 1);' "$SQLITE_FILE" "$DBDUMP"; then
    rm -f "$DBDUMP"
    echo "::error::The SQLite backup failed (is the sqlite3 PHP extension enabled?). The live site is untouched. Copy the file yourself and run again with skip_db_dump=skip."; exit 1
  fi
  echo "== Database restore point: $DBDUMP ($(du -h "$DBDUMP" | cut -f1)), integrity ok  [restore: php artisan down, copy it over $SQLITE_FILE, remove $SQLITE_FILE-wal and -shm, php artisan up]"
else
  echo "::error::DB_CONNECTION is '${DBC:-unset}': this pipeline can copy pgsql, mariadb and sqlite only. Take your own database backup and run again with skip_db_dump=skip. The live site is untouched."; exit 1
fi
if [ -n "$DBDUMP" ]; then
  chmod 600 "$DBDUMP"
  ls -1t "$HOME"/dot-tutor-db-* 2>/dev/null | tail -n +4 | xargs -r rm -f
fi

# ---- application folder guard (tolerant: it cannot fail the deploy)
# $DEPLOY_PATH sits inside the docroot (~/<host>/<key>), so without a deny file the web
# server hands out its database, logs and vendor/ (found 2026-10-20). Same rules as
# app-folder-guard.yml "apply". Placed BEFORE maintenance mode on purpose: a mistake here
# can never leave the site down. The file is untracked, so the `git reset --hard` below
# does not touch it. set +e and the `||` fallbacks keep a hiccup from failing the run.
DOCROOT_IS_PUBLIC=0
set +e
GUARD_HT="$DEPLOY_PATH/.htaccess"
GUARD_PARENT="$(cd "$(dirname "$DEPLOY_PATH")" 2>/dev/null && pwd -P)" || GUARD_PARENT=""
# Once the subdomain's document root is <app>/public (the docroot move, InfoDot docs S-2e) the app
# folder is not served at all, and a deny file in it would block the whole site: do not write one.
# The host's own answer decides; a marker file is the fallback if the lookup fails.
APP_REAL="$(cd "$DEPLOY_PATH" 2>/dev/null && pwd -P)" || APP_REAL=""
CURRENT_DOCROOT="$(uapi --output=json DomainInfo single_domain_data domain=tutor.infodot.co.za 2>/dev/null | sed -n 's/.*"documentroot" *: *"\([^"]*\)".*/\1/p' | head -1)"
if [ -n "$APP_REAL" ] && { [ "$CURRENT_DOCROOT" = "$APP_REAL/public" ] || [ -f "$DEPLOY_PATH/.docroot-is-public" ]; }; then
  echo "== app-folder guard: skipped (the document root is $APP_REAL/public; the app folder is not served)"
  DOCROOT_IS_PUBLIC=1
elif [ -z "$GUARD_PARENT" ] || [ "$GUARD_PARENT" = "$(cd "${HOME:-/nonexistent}" 2>/dev/null && pwd -P)" ]; then
  echo "== app-folder guard: skipped (the app folder is not inside a docroot; a deny file there would block the whole site)"
elif [ -f "$GUARD_HT" ] && grep -q 'Require all denied' "$GUARD_HT"; then
  echo "== app-folder guard: already present"
elif [ -f "$GUARD_HT" ]; then
  cp "$GUARD_HT" "$GUARD_HT.before-guard" && printf '\n# Dot: the application folder is never served.\nRequire all denied\n' >> "$GUARD_HT" && echo "== app-folder guard: appended (original kept as .htaccess.before-guard)" || echo "::warning::app-folder guard: could not append to the app folder .htaccess; continuing"
else
  printf '# Dot: the application folder is never served.\nRequire all denied\n' > "$GUARD_HT" && echo "== app-folder guard: written (new file)" || echo "::warning::app-folder guard: could not write the app folder .htaccess; continuing"
fi
set -e

# A failure leaves the site exactly as it is -- DOWN if maintenance
# mode had started -- and says which, with the way back.
trap 'if [ -f storage/framework/down ]; then echo "::error::The deploy failed AFTER maintenance mode started. The site was left DOWN on purpose. Rollback copy: $BACKUP. Database copy: ${DBDUMP:-none}. Inspect the log above (or server-logs.yml) and run this workflow again, or restore the copies and run: php artisan up"; else echo "::error::The deploy failed BEFORE maintenance mode started; the site is still serving the previous release. Rollback copy: $BACKUP."; fi' ERR

# Git hooks on the host never run during a release. The Forms host's old
# checkout carried a Git LFS post-checkout hook but no git-lfs, so its
# first adopt died on `git checkout` AFTER maintenance mode started.
export GIT_CONFIG_COUNT=1 GIT_CONFIG_KEY_0=core.hooksPath GIT_CONFIG_VALUE_0=/dev/null

# ---- code
if [ ! -d .git ]; then
  if [ "$MODE" != "adopt" ]; then
    echo "::error::$DEPLOY_PATH is not a git checkout yet. Run drift.yml, read it, then run this workflow once with confirm=adopt."; exit 1
  fi
  $PHP artisan down --retry=30 || true
  git init -q
  git remote add origin "$REPO_URL"
  git fetch -q origin "$REFSPEC"
  git reset -q "origin/$BRANCH"
  echo "== Tracked files that differ on the host (replaced by origin/$BRANCH; copies are in the rollback tar):"
  git status --short | grep -v '^??' || echo "   (none)"
  git checkout -q -- .
  git checkout -q -B "$BRANCH" "origin/$BRANCH"
else
  echo "== Current release: $(git rev-parse --short HEAD)"
  if [ "$MODE" = "adopt" ]; then
    # The folder is already a checkout, but of the host's own history
    # (commits that were never pushed). Keep that history on a branch
    # before main replaces the files, so nothing is lost even if the
    # rollback copy is later deleted.
    KEEP="host-before-adopt-$STAMP"
    git branch -f "$KEEP" HEAD
    echo "== Host history kept on local branch $KEEP (also inside the rollback copy)."
    echo "== Remote before: $(git remote get-url origin 2>/dev/null | sed 's#//[^@/]*@#//#' || echo none)"
    if git remote get-url origin >/dev/null 2>&1; then git remote set-url origin "$REPO_URL"; else git remote add origin "$REPO_URL"; fi
    echo "== Tracked files that differ or are deleted on the host (replaced by main; copies are in the rollback tar):"
    git status --short | grep -v '^??' | head -40 || echo "   (none)"
  fi
  git fetch -q origin "$REFSPEC"
  $PHP artisan down --retry=30 || true
  git reset --hard "origin/$BRANCH"
  git checkout -q -B "$BRANCH" "origin/$BRANCH"
fi
echo "== Code: $(git rev-parse --short HEAD) ($BRANCH)"

# ---- files on the host that main does not have
# Untracked files survive a takeover on purpose (.env, uploads, local
# state), so say what they are instead of only counting them.
UNTRACKED="$(git ls-files --others --exclude-standard | grep -vE '^(storage/|bootstrap/cache/|public/build|database/[^/]*[.]sqlite|[.]htaccess)' || true)"
if [ -n "$UNTRACKED" ]; then
  echo "== Files on the host that main does not have (kept; first 40):"
  printf '%s\n' "$UNTRACKED" | head -40 | sed 's/^/   /'
fi
# A host-only MIGRATION is the exception: `migrate` would run it next to
# main's own files. On the real Dot.Projects host a leftover
# 2026_06_27_000001_create_projects_table sorts before main's
# create_projects migration, which is not guarded by hasTable, so a
# normal deploy would fail AFTER maintenance mode started (reproduced on a
# fake host). Move such files aside, never delete them; they are also
# in the rollback copy.
ORPHANS="$(git ls-files --others --exclude-standard -- database/migrations || true)"
if [ -n "$ORPHANS" ]; then
  QUARANTINE="$HOME/dot-tutor-quarantine-$STAMP"
  mkdir -p "$QUARANTINE"
  printf '%s\n' "$ORPHANS" | while IFS= read -r f; do mv "$f" "$QUARANTINE/"; done
  echo "== Moved host-only migration file(s) aside (not in main; they would run beside main's own):"
  printf '%s\n' "$ORPHANS" | sed 's/^/   /'
  echo "   now in $QUARANTINE"
fi

composer install --no-interaction --optimize-autoloader --no-dev

# ---- production invariants
# APP_DEBUG=true makes any error, even a harmless 405, answer every
# visitor with a ~840 KB debug page (ecosystem audit D9). Forced off
# BEFORE the config cache is built so a hand-edited .env cannot put
# it back.
if grep -q '^APP_DEBUG=' .env; then
  sed -i 's/^APP_DEBUG=.*/APP_DEBUG=false/' .env
else
  printf '\nAPP_DEBUG=false\n' >> .env
fi
echo "== APP_DEBUG forced to false: $(grep '^APP_DEBUG=' .env | tail -1)"
# APP_ENV=local on a live site mislabels errors and lets code that branches
# on the environment behave as in development. Dot.Tutor's own checks all want
# production here: the Demo* seeders refuse it and tutor:preflight judges by it.
if grep -q '^APP_ENV=' .env; then
  sed -i 's/^APP_ENV=.*/APP_ENV=production/' .env
else
  printf '\nAPP_ENV=production\n' >> .env
fi
echo "== APP_ENV forced to production: $(grep '^APP_ENV=' .env | tail -1)"
# Not changed here (each is a choice about this host), but never silent.
if grep -qE '^APP_URL=http://' .env; then echo "::warning::APP_URL is http://, not https://; set it to the https address."; fi
if [ "$(envval BROADCAST_CONNECTION)" = "reverb" ]; then
  echo "::warning::BROADCAST_CONNECTION=reverb, but Reverb cannot run on shared cPanel. Dot.Tutor broadcasts nothing (screens poll); set BROADCAST_CONNECTION=log."
fi
for KEYNAME in QUEUE_CONNECTION CACHE_STORE SESSION_DRIVER; do
  if [ "$(envval "$KEYNAME")" = "redis" ]; then echo "::warning::$KEYNAME=redis, but this host has no Redis. Use database."; fi
done
if [ "$(envval QUEUE_CONNECTION)" = "sync" ]; then
  echo "::warning::QUEUE_CONNECTION=sync: Paystack webhooks and notification delivery run inside the web request and the cron worker has nothing to do. Use database."
fi
# ---- frontend: swap the staged build in, keep the docroot copy in step
# public/build is gitignored, so git never refreshes it. The docroot
# may serve its own build/ (a symlink, or on this host sometimes a
# separate copy: Dot.Doc 404'd assets for days that way), and the
# browser reads THAT one while @vite reads this app's manifest.
rm -rf public/build.old
[ -d public/build ] && mv public/build public/build.old
mv public/build.incoming public/build
rm -rf public/build.old
LINK="$DOCROOT/build"
if [ "$DOCROOT_IS_PUBLIC" = "1" ]; then
  echo "== docroot is $APPDIR/public itself; build/ is served directly"
elif [ -L "$LINK" ]; then
  echo "== docroot build/ is a symlink; nothing to copy"
elif [ -d "$LINK" ]; then
  rsync -a --delete public/build/ "$LINK/"
  echo "== docroot build/ is a real directory; mirrored from public/build"
else
  ln -s "$APPDIR/public/build" "$LINK"
  echo "== docroot build/ did not exist; linked to $APPDIR/public/build"
fi

# ---- every other public file: fonts/, icons/, images/, comms/, comms-sw.js, robots.txt, favicons
# Same trap as build/: the docroot may hold COPIES of public/ files that git never refreshes (InfoDot R-17, the
# Dopemine pilot). R-47 adds self-hosted fonts, two icon sprites, the push script and the service worker, so
# every top-level entry of public/ except the build folders, index.php, .htaccess, hot and storage is kept in
# step, and a new static file is picked up without editing this workflow:
#   a folder - missing in the docroot: linked to <app>/public/<name>; a symlink: left alone; a real folder:
#              rsync -a (adds and overwrites the files the app ships, DELETES nothing);
#   a file   - missing: linked; a symlink or identical: left alone; different: the docroot copy is moved to
#              ~/dot-tutor-docroot-before-<time>/ (outside every web root) and replaced by a link.
# comms-sw.js must sit at the docroot ROOT: its scope is the folder it is served from, and push.js registers it
# as /comms-sw.js with scope /. Nothing under storage/ is ever synced: uploads live on private disks.
if [ "$DOCROOT_IS_PUBLIC" = "1" ]; then
  echo "== static files: the document root is $APPDIR/public itself; nothing to sync"
else
  KEPT="$HOME/dot-tutor-docroot-before-$STAMP"
  for ENTRY in $(cd public && ls -A); do
    case "$ENTRY" in
      build|build.incoming|build.old|index.php|.htaccess|hot|storage|.gitignore|.DS_Store) continue ;;
    esac
    SRC="public/$ENTRY"; DST="$DOCROOT/$ENTRY"
    if [ -d "$SRC" ] && [ ! -L "$SRC" ]; then
      if [ -L "$DST" ]; then echo "== static $ENTRY/: docroot entry is a symlink; nothing to copy"
      elif [ -d "$DST" ]; then
        rsync -a "$SRC/" "$DST/"
        echo "== static $ENTRY/: docroot is a real directory; mirrored from public/$ENTRY (nothing deleted)"
      elif [ -e "$DST" ]; then echo "::warning::static $ENTRY: $DST exists and is not a directory; left alone"
      else
        ln -s "$APPDIR/public/$ENTRY" "$DST"
        echo "== static $ENTRY/: did not exist in the docroot; linked to $APPDIR/public/$ENTRY"
      fi
    else
      if [ -L "$DST" ]; then :
      elif [ ! -e "$DST" ]; then
        ln -s "$APPDIR/public/$ENTRY" "$DST"
        echo "== static file $ENTRY: linked into the docroot"
      elif [ -f "$DST" ] && ! cmp -s "$SRC" "$DST"; then
        mkdir -p "$KEPT" && chmod 700 "$KEPT"
        mv "$DST" "$KEPT/$ENTRY"
        ln -s "$APPDIR/public/$ENTRY" "$DST"
        echo "== static file $ENTRY: the docroot held an older copy (kept in $KEPT); now linked to the app's file"
      fi
    fi
  done
  # R-47 moved the classroom sprite to icons/classroom.svg: a classroom/ folder left in the docroot would shadow
  # the /classroom page on Apache (a real folder is served before index.php). Move it out, never delete it.
  if [ -e "$DOCROOT/classroom" ] && [ ! -e public/classroom ]; then
    mkdir -p "$KEPT" && chmod 700 "$KEPT"
    mv "$DOCROOT/classroom" "$KEPT/classroom"
    echo "== docroot classroom/ moved to $KEPT: it would shadow the /classroom page"
  fi
fi

# ---- private storage every domain writes to (never under the docroot)
mkdir -p storage/app/private/safety storage/app/private/learning storage/app/private/lesson-resources \
         storage/framework/cache storage/framework/sessions storage/framework/views storage/logs bootstrap/cache

# ---- database
echo "== Pending migrations:"
$PHP artisan migrate:status --pending 2>&1 | tail -25 || true
if [ "$MIGRATE" = "yes" ]; then
  $PHP artisan migrate --force
  # ---- reference data. Languages, countries, curricula, levels, the subject catalogue, offerings, starter
  # topics and public universities, and the mapping of pre-R-47 subjects onto the catalogue (no id changes, no
  # level text rewritten). Idempotent: only missing rows are inserted, nothing an operator edited is
  # overwritten, nothing is deleted. It is not a migration (D-202), so it runs here, after every migrate.
  $PHP artisan academic:sync
else
  echo "== Migrations NOT run (takeover). Read the list above; the next confirm=deploy runs them, or re-run with migrate=migrate."
fi

# Targeted clears, NOT optimize:clear: that also empties the cache
# store, which here is the database. If the host database lacks the
# cache table the deploy would crash with the site in maintenance
# mode (found by running this script against a fake host), and a
# release has no business flushing sessions' companions anyway.
$PHP artisan config:clear
$PHP artisan route:clear
$PHP artisan view:clear
$PHP artisan event:clear
$PHP artisan config:cache
$PHP artisan route:cache
$PHP artisan view:cache
$PHP artisan event:cache
$PHP artisan schedule:list

# ---- the environment, the data and the build, judged by the app itself. FAIL lines stop the release with
# the site still in maintenance mode; WARN, INFO and OFF lines never do (Paystack, mail, AI, push, TURN and
# operators are owner steps the preflight names: read its "Can a learner book a paid lesson?" line). Skipped
# on a takeover that did not migrate: the schema is knowingly behind then.
if [ "$MIGRATE" = "yes" ]; then
  if ! $PHP artisan tutor:preflight; then
    echo "::error::tutor:preflight reported FAIL lines (above). The site stays in maintenance mode on purpose. Fix the cause (usually .env, a PHP extension or limit in cPanel, or a folder permission) and run the workflow again; it brings the site back up itself. Rollback copy: $BACKUP. Database copy: ${DBDUMP:-none}."; exit 1
  fi
else
  echo "== tutor:preflight skipped: this takeover did not run migrations."
fi

$PHP artisan up
trap - ERR
echo "== Deployed: $(git rev-parse --short HEAD)"
