# Muse Agent

A small local file manager and shell that lets the [Muse](https://chromewebstore.google.com/detail/muse-from-meta/jnakhhjmpmoohbjgfccbccfoifnmbdjd) browser agent work inside **one folder** on your computer. You can use the page yourself too: browse, edit, upload, zip, unzip, move, copy, delete, run commands.

It is a PHP server and a plain HTML/CSS/JS page. No build step, no dependencies, no account. Free to use (MIT).

> Muse Agent is an independent open source project. It is not affiliated with or endorsed by the makers of the Muse extension.

## Start (Windows)

1. Download the latest zip from **Releases** (or clone this repo) and unzip it anywhere.
2. Run `run.bat`.
3. On the first run it asks for the folder Muse is allowed to work in. Paste the full path.
4. The page opens at http://localhost:8080.

`run.bat` prepares everything it needs and installs only what is missing:

| Needs | If missing |
| --- | --- |
| PHP 8 with the zip extension | A portable PHP is downloaded from windows.php.net into `app\php` (about 30 MB, SHA256 checked, trimmed to the files Muse Agent uses, no admin rights, nothing installed system-wide) |
| Microsoft Visual C++ runtime | Installed only if PHP does not start. Windows asks you to approve it |
| `proc_open` (terminal) | Enabled for Muse Agent only, if `php.ini` disables it |

The check runs on the first run only and the result is saved in `Documents\Muse AI Agent\userconfig\deps.cfg`. An internet connection is needed only when something is missing. Run `run.bat recheck` to check again, or delete `app\php` to force a fresh PHP download.

Other commands:

| Command | What it does |
| --- | --- |
| `run.bat reset` | Choose another controlled folder |
| `run.bat network on` / `off` | Allow or block downloads and uploads from terminal commands (off by default) |
| `run.bat recheck` | Check the dependencies again |

Linux and macOS are not packaged, but the server runs there: `MUSE_ROOT=/path/to/folder MUSE_PORT=8080 php -S 127.0.0.1:8080 -t app app/server.php` (from the repo root, PHP 8 with zip).

## Security: read this first

Muse Agent gives a web page, and the agent driving it, the power to read, change and delete files and to run commands. Know what protects you and what does not.

**What it does**

- Listens on `127.0.0.1` only and refuses any request whose `Host` is not `localhost` / `127.0.0.1` on its port (blocks DNS rebinding). Cross-site requests and writes without the custom header are refused. The page cannot be framed by other sites.
- Every file path is resolved with `realpath()` and must stay inside the controlled folder. `..`, absolute paths, links that point outside, broken links that point outside and zip entries that climb out (zip slip) are refused.
- The `muse-agent` application folder is protected from changes when it sits inside the controlled folder.
- Actions are written to `app/logs/` (one JSON-lines file per day, never committed).

**What it does not do**

- **There is no password or key.** Any program running on your computer, including other users' programs on a shared machine, can call the API.
- **The terminal check is a text filter, not a sandbox.** It blocks commands that name paths outside the folder, system commands and (by default) network tools. A program you run inside the folder (`python -c`, `node -e`, a script) can still do anything your Windows account can do.
- Delete, rename and create run immediately, with no confirmation and no trash. Deletion is permanent.
- There are no limits on file size, command time or output.

**Recommended**: use a dedicated folder, run it from a limited (non-admin) Windows account, keep `network` off, do not forward or expose port 8080, and keep the terminal for projects you trust. `run.bat` warns when it runs as administrator. For real isolation use a separate account or a virtual machine.

## Features

- **Files**: browse, create, edit, rename, move, copy, delete, upload (button, drag and drop, or paste text/Base64), preview images, video, audio and PDF.
- **Batch**: tick rows (shift+click for a range) and Zip, Download ZIP, Unzip, Move, Copy or Delete in one go.
- **ZIP**: zip any file or folder, unzip any zip. Zipping a folder skips every `node_modules` folder and every `out` folder next to one, unless you select them yourself or pass `all`.
- **Terminal**: PowerShell (5.1) and CMD, run from the open folder and kept inside the controlled folder. `folderAPI.info()` reports the shells, their notes and whether network is on.
- **Log**: every action with time, actor (`ui` or `muse`), path, result and duration.
- **Muse**: `window.folderAPI` for the agent, with instructions in [`app/MUSE.md`](app/MUSE.md). Edit that file to change how Muse behaves. If `folderAPI` is not reachable from the extension context, use `window.postMessage({ type: 'muse:call', id, method, args }, '*')` and read the reply of type `muse:result`.
- **No browser popups**: no alert, confirm, prompt or file picker dialogs. Everything shows in the page.
- **Video**: ranges are served in 4 MB pieces, so pausing a video never blocks the page (PHP's built-in server on Windows answers one request at a time).

## Layout

```
run.bat              start here
app/
  server.php         server, path protection, terminal guard, logger
  setup.ps1          downloads PHP / the VC++ runtime, called by run.bat
  MUSE.md            instructions for Muse (permissions, API, zip and batch rules)
  ui/                index.html, app.css, app.js, muse.ico
  php/               portable PHP, created on the first run (not in the repo)
  logs/              action log, created at run time (not in the repo)
  config.txt         the controlled folder, created on the first run (not in the repo)
tests/smoke.php      end-to-end test of the server
```

## Settings

| Setting | How | Default |
| --- | --- | --- |
| Controlled folder | first run and `run.bat reset` (saved in `app/config.txt`). `MUSE_ROOT` when you start the server by hand | asked on first run |
| Port | `PORT` at the top of `run.bat`. `MUSE_PORT` when you start the server by hand. Keep 8080, the extension and docs assume it | 8080 |
| Log time zone | `MUSE_TZ`, for example `Africa/Cairo` | PHP `date.timezone`, otherwise UTC |
| Network for commands | `run.bat network on` / `off` | off |

## Development

```
php -l app/server.php
php tests/smoke.php
```

The smoke test starts the real server on a free port with temporary folders and checks files, upload, zip, zip slip, links, path protection, protection of the application folder, video ranges, the terminal and the log. It runs on Windows and Linux. GitHub Actions runs it on both, and also runs `app/setup.ps1` on a clean Windows machine and tests with the PHP it downloads.

Pushing a tag like `v1.0.0` builds `muse-agent.zip` (runtime files only, `run.bat` with Windows line endings) and attaches it to a GitHub release.

## License

MIT, see [LICENSE](LICENSE).
