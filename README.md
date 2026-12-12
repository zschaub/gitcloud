# GitCloud Nextcloud App README

> **Status: beta.** GitCloud is pre-1.0 software. It works, and every release is tested on Nextcloud 33, 34 and 35, but it hasn't seen wide use yet. Back up important files, and keep a copy of your GitCloud history (**Settings > Personal > GitCloud > Download backup**). From 0.3.5 on, upgrades between releases are supported through normal database migrations.

## Project Overview
`GitCloud` is a **standalone Nextcloud app** that brings basic, user-friendly Git functionality directly into the file manager interface. The goal is to allow users to manage version control operations (like committing changes or rolling back snapshots) without leaving the cloud storage context.

**No GitHub connection.** GitCloud does not connect to GitHub (or any remote repository service). It operates entirely within your local Nextcloud instance, managing only files that you have checked out and work with locally. This is a self-contained app — no remotes, push/pull, or external account configuration.

## Requirements

- **A `git` binary must be available to the PHP process** (e.g. `www-data`/php-fpm) on the Nextcloud server — either installed on its `PATH`, or bundled with GitCloud as a statically-linked binary. An admin picks which from **Settings > Administration > GitCloud**: **Automatic** (prefer the bundled static binary, fall back to system git — the default), **System git** (always use PATH git), or **Static git** (always use the bundled binary, with no PATH fallback). The bundled binary is fetched either from the command line (`php build/fetch-git-static.php` in an installed app, or `composer fetch-git-static` in a source checkout) or with the **Download static git** button on that same settings page (since 0.2.5); both download and sha256-verify a pinned release of the companion [`gitcloud-git-static`](https://github.com/zschaub/gitcloud-git-static) project. This has been verified end-to-end against a real running instance — see [ROADMAP.md](ROADMAP.md)'s Phase 3 "Integrate static git" item. GitCloud has no PHP git library either way — every operation (`VcsService::runGit`/`runGitConfigGet`/`runGitConfigSet`) shells out directly to a `git` executable via `proc_open`. If no git binary can be found (bundled or on PATH, per the selected mode), commit/rollback/status requests fail with a clear error message rather than a generic one.
- **Files must be in the user's own personal files.** GitCloud's Git working tree is the user's home storage only (`<data>/<user>/files`), so **group folders, shared folders received from other users, and external storages are not supported** — their files physically live elsewhere (a group folder's under `<data>/__groupfolders/<id>/`) and can't be addressed inside the repository. Since 0.2.10 GitCloud says so up front: "Add to GitCloud" doesn't appear on those files, and a commit that reaches one (e.g. a personal folder with a group folder nested inside it) is rejected with a clear message naming the offending path, rather than failing with a raw git error. Supporting them is a roadmap item — see [ROADMAP.md](ROADMAP.md)'s Phase 4.
- **PHP 8.1+** (see `composer.json`) - in practice whatever your Nextcloud needs, which is stricter: PHP ≥ 8.2 for Nextcloud 33 and 34, PHP ≥ 8.3 for Nextcloud 35.
- **Composer**, only needed when installing from source, to install PHP dependencies and generate the autoloader (`vendor/` is not committed to the repo; release tarballs include it).
- **Node ^24 and npm ^11.3**, only needed when installing from source, to build the frontend assets (see `package.json`; release tarballs include them). This is the same toolchain Nextcloud 33, 34 and 35 themselves build with.

## Known limitations

- **Only your own personal files.** Group folders, folders shared with you and external storages aren't supported: "Add to GitCloud" is hidden on them, and a commit that reaches one is rejected with a message naming the path. Support is a Phase 4 candidate in [ROADMAP.md](ROADMAP.md).
- **Local only.** There are no remotes, push or pull. An opt-in sync with a remote Git repository (any HTTPS Git host, using system git) is planned as Phase 5, see [ROADMAP.md](ROADMAP.md).
- **A `git` binary is required** (see Requirements). The bundled static git is built for Linux on amd64 and arm64 only.
- **Nextcloud 33, 34 and 35 only.** Nextcloud 32's Files app uses an older file-action API, so "Add to GitCloud" would never appear there.
- **Edits aren't committed automatically.** GitCloud auto-commits deletes, renames, moves and trash restores of files it already tracks; changing a file's content shows it as **Modified** until you commit it.
- **Renamed files and rollback.** Folder rollback skips files renamed since the chosen snapshot and lists them; roll those back from their own History.
- **Diffs** compare a snapshot with the one before it, or the file on disk with a snapshot. You can't yet pick two arbitrary snapshots to compare, and the commit dialog shows no preview for a folder.
- **Ignore patterns** are a simplified gitignore: no negation (`!pattern`) and no `**`.
- **Download with history** exports one whole folder at a time, up to 1 GB and 5,000 commits. Exporting a selection of files isn't supported yet.

## Installation

GitCloud supports **Nextcloud 33, 34 and 35** (`min-version="33" max-version="35"` in `appinfo/info.xml`); other versions aren't supported.

### Try it with Docker

To try GitCloud without touching an existing server, `quickstart.sh` starts a throwaway Nextcloud in Docker with the latest GitCloud release installed and enabled. It needs `docker`, `curl` and `sha256sum`:

```sh
curl -fsSLO https://raw.githubusercontent.com/zschaub/gitcloud/main/quickstart.sh
bash quickstart.sh                 # Nextcloud 35 on http://localhost:8080
bash quickstart.sh --nextcloud 33 --port 8081 --name gc33
bash quickstart.sh --down          # remove the container and its data
```

It prints the admin password when it finishes. Nextcloud is only reachable from this machine (`127.0.0.1`), uses SQLite, and isn't meant for real data. `bash quickstart.sh --help` lists every option.

### Install from a release (recommended)

1. **Download** `gitcloud-X.Y.Z.tar.gz` and `gitcloud-X.Y.Z.tar.gz.sha256` from the [latest GitHub release](https://github.com/zschaub/gitcloud/releases/latest), and check it: `sha256sum -c gitcloud-X.Y.Z.tar.gz.sha256`. The tarball is ready to run — the frontend and PHP autoloader are already built, so you don't need Node or Composer.
2. **Extract it into your Nextcloud apps directory** — e.g. `tar -xzf gitcloud-X.Y.Z.tar.gz -C /path/to/nextcloud/apps` (or your custom apps path if `config.php`'s `apps_paths` points elsewhere, such as `custom_apps/` in the official Docker image). This creates `apps/gitcloud`. Make sure the files are owned by the user PHP runs as (e.g. `chown -R www-data:www-data apps/gitcloud`).
3. **Make sure a `git` binary is available** to the PHP process user — either installed on its `PATH`, or GitCloud's bundled static git, fetched with `php apps/gitcloud/build/fetch-git-static.php` (run as the PHP user) or, after enabling the app, with **Download static git** in **Settings > Administration > GitCloud**. The release tarball doesn't include the static binary itself. See Requirements above; GitCloud reports a clear error on first use if it can't find one.
4. **Enable the app** — in Nextcloud, go to **Settings > Apps**, find GitCloud, and click **Enable**, or run `occ app:enable gitcloud` from the server.

To **upgrade**, replace the `gitcloud` directory with the new release's and run `occ upgrade` (or open Nextcloud in the browser and follow the upgrade prompt). A bundled static git in `bin/` isn't part of the tarball, so fetch it again afterwards if you use it.

### Install from source

1. **Clone this repo** into a temporary location, then **move it into your Nextcloud apps directory** (`apps/gitcloud`, or your custom apps path), owned by the PHP user as above.
2. **Build it**, from inside the `gitcloud` app directory:
   - `composer install --no-dev` — installs PHP dependencies and generates the autoloader (`vendor/` is not committed to the repo).
   - `npm install && npm run build` — compiles the frontend into `js/`/`css/` (also not committed).
3. **Make sure a `git` binary is available**, as in step 3 above (`composer fetch-git-static` is the source-checkout shortcut for the static binary).
4. **Enable the app**, as in step 4 above.

### Uninstall

1. **Optionally, keep the history first.** Each user can download a copy from **Settings > Personal > GitCloud > Download backup**.
2. **Remove the app:** `occ app:remove gitcloud`, or disable and remove it in **Settings > Apps**. This deletes the `gitcloud` app directory, including a bundled static git in `bin/`.

Nothing else is removed. GitCloud has no uninstall steps, so each user's Git repository (`<data>/<user>/gitcloud`, plus a `gitcloud.lock` beside it), the `gitcloud_snapshots` database table and GitCloud's admin and personal settings all stay. Installing GitCloud again later picks them up where it left off.

To remove the history for good, have each user use **Delete history** in **Settings > Personal > GitCloud** before you remove the app; that wipes both the Git history and the snapshot rows. Deleting the `gitcloud` directories by hand instead leaves the snapshot rows behind, and a later reinstall would list snapshots it can no longer restore.

## Usage

1. **Commit a file or folder.** In the Nextcloud Files app, right-click any file or folder and choose **Add to GitCloud** from the context menu. Enter a commit message and confirm — the file (or, for a folder, every file inside it, including nested subfolders) is staged and committed to GitCloud's Git repository. Before committing, each selected text file that has changed since its last commit (or is new) has a **Show changes** button with a line-by-line diff of what you're about to commit; binary files, unchanged files and folders don't.
   - *Only files in your own personal files can be committed* (see Requirements): the action is hidden on group folders, shared folders and external storages, and committing a personal folder containing one of those is rejected with a message naming the path responsible.
2. **Open the GitCloud tab.** Select **GitCloud** in the app menu at the top of Nextcloud to open the dashboard.
   - **Overview** lists every directory you've committed files under, with aggregate stats (files tracked, directories, total size, Git status) and a search box to filter the list.
   - Selecting a directory switches to **Directory Detail**, showing that directory's committed files with a per-file status of Modified, Unchanged, Uncommitted (present on disk but never committed), or Deleted. The Committed Directories list on Overview also shows "N modified"/"N uncommitted" pills per directory. From here you can select files and commit further changes, or open a file's **History** to view its snapshot timeline and roll back to an earlier version. Each snapshot has a **Show changes** button that shows a line-by-line diff of what it changed compared with the snapshot before it, and the rollback confirmation shows exactly what rolling back will change on disk before you confirm.
   - **In the Files app**, the sidebar of any file in your own files has a **GitCloud** tab with the same snapshot timeline, **Show changes** diffs and rollback, so you don't have to open the dashboard. A file that was never committed shows a hint to use **Add to GitCloud**.
   - Directory Detail's **Roll back this folder…** button restores the whole folder, subfolders included, to how it looked at an earlier moment. Pick the moment from a timeline of every snapshot in the folder, check the file-by-file diff, then confirm. The whole rollback is one commit. Files added after that moment are kept, nothing is deleted, and files renamed since are skipped (roll those back from their own History).
   - Any snapshot can be given a name, such as "v1 final", with its **Name snapshot** button in a file's History (dashboard or Files sidebar) or in the folder rollback timeline. A name belongs to the whole commit, so every file saved in that commit shows it. Names can be changed or removed, and each name can be used only once. Each one is stored as a Git tag, so it also appears in **Download with history** exports and in your history backup.
   - Directory Detail's **Download with history** button (also **Download with GitCloud history** in the Files app's right-click menu on a folder) downloads the folder as a zip you can open as an ordinary Git project: the folder's last committed content plus a `.git` holding only that folder's history, with the original commit messages and dates. Uncommitted edits aren't included, and neither is the history of any other folder.
   - Each file has a **Stop tracking** button, and Directory Detail has a **Stop tracking this folder** button (which also covers nested subfolders), to remove GitCloud's own snapshot history for that file/folder after a confirmation prompt. This only affects GitCloud's dashboard/bookkeeping — the file itself, and any Git history already committed for it, are left completely untouched on disk.
   - **Activity:** commits, auto-commits, rollbacks, snapshot names and history deletion appear in Nextcloud's Activity app (with a **GitCloud** filter) and in each file's **Activity** tab in the Files sidebar. A commit of several files is merged into one line. You can turn them off, or turn on email for them, under Settings > Personal > Notifications.
3. **Delete, rename, or move a tracked file however you normally would** (Files app, WebDAV, sync client, etc.) — no need to do this "through" GitCloud. GitCloud detects the change immediately and auto-commits it to keep its history in sync: a deleted file shows a **Deleted** status in Directory Detail (its History and Rollback still work, and rolling back recreates the file); a renamed or moved file's history automatically follows it to its new location; restoring a deleted file from Nextcloud's trash automatically re-commits it and clears its **Deleted** status.
4. **Configure GitCloud in Nextcloud Settings.**
   - **Settings > Administration > GitCloud** lets an admin set the maximum file size GitCloud will commit and whether an oversized file blocks the commit (default) or is committed anyway with a warning, and choose which `git` binary to use (Automatic, System git, or Static git — with a "Download static git" button when a bundled binary isn't present yet, or a "Check for updates" button once one is, which offers to update it if this version of GitCloud pins a newer build than what's installed).
   - **Ignore patterns** keep noise such as Office lock files (`~$report.docx`), LibreOffice locks (`.~lock.report.odt#`), `*.tmp` and `.DS_Store` out of GitCloud. An admin list (pre-filled with those defaults) is set on the administration page, and each user can add their own on the personal page; both apply together. Matching files don't appear as Uncommitted and are skipped when a folder is committed. A file you select explicitly is still committed, and a file GitCloud already tracks stays tracked. The syntax is a simplified gitignore: `*.tmp` matches a name in any folder, `Drafts/*.md` matches from the top of your files, and a trailing `/` (`node_modules/`) matches a whole folder.
   - **Settings > Personal > GitCloud** lets each user download a backup of their GitCloud commit history (a `.tar.gz` of the underlying Git repository directory, not their files) for safekeeping outside Nextcloud, or permanently delete that history (a full Git history wipe, not just the visible list) to reclaim disk space; their current files are not affected either way.
5. **GitCloud's Git repository lives outside your files, where Nextcloud can't reach it.** It is stored at `<data>/<your user>/gitcloud` — a sibling of your `files` directory, alongside Nextcloud's own per-user directories like `files_trashbin` and `files_versions` — rather than as a `.git` folder inside your files. Since Nextcloud only ever exposes `files/` as your storage, the repository simply doesn't appear in the Files app, WebDAV, mobile apps or sync clients: there's nothing to browse into, nothing to accidentally drop a file into, and nothing to delete, rename or overwrite. Use the Settings > Personal backup/delete actions above to manage GitCloud's history. (Up to and including 0.2.7 the repository lived at `files/.git` and was protected by delete/rename/write guards instead; upgrading relocates it automatically, and those guards are still in place as a safety net.)

## Current State

- **App Name:** GitCloud
- **Base Directory:** `gitcloud`
- **Status:** Phase 1 and Phase 2 complete, plus admin/personal Settings pages (max file size limit, personal commit-history backup/deletion), automatic tracking of files deleted/renamed/moved outside GitCloud, a Git repository stored outside the user's files so Nextcloud can't reach it, and a bundled static `git` binary option. **Phase 3** (closing gaps and small fixes) is **complete** as of 0.2.11: the nine defects logged by a full code review on 2026-09-13, the eleven logged by a second deep review on 2026-09-15 — including two that could lose file content, and four accessibility defects — and that review's maintenance sweep are all done, each verified end-to-end against a real running instance. As of 0.3.0 it runs on **Nextcloud 33, 34 and 35**. **Phase 4** (genuinely new capabilities) is exploratory; its first feature, snapshot diffs, shipped in 0.3.1 (History drawer and rollback confirmation) and 0.3.2 (commit dialog preview), whole-folder rollback to a point in time followed in 0.3.3, admin and per-user ignore patterns in 0.3.4, downloading a folder with its own Git history and a GitCloud history tab in the Files app's sidebar in 0.4.0, and named snapshots (stored as Git tags) and GitCloud entries in Nextcloud's Activity stream in 0.5.0. **Phase 5**, an opt-in two-way sync with a remote Git repository over HTTPS, is planned but not built; until it ships, GitCloud stays fully local. **0.3.5 is the first public release**, published on [GitHub Releases](https://github.com/zschaub/gitcloud/releases) as a ready-to-install tarball, with a Docker quickstart script for trying it out. See [ROADMAP.md](ROADMAP.md) for the full phase-by-phase breakdown and future plans.

## License and changes

GitCloud is licensed under the [AGPL-3.0-or-later](LICENSE). Every release's changes are listed in [CHANGELOG.md](CHANGELOG.md). Report bugs on the [issue tracker](https://github.com/zschaub/gitcloud/issues). Report security problems privately, as described in [SECURITY.md](SECURITY.md). Contributors follow the [Code of Conduct](CODE_OF_CONDUCT.md).
