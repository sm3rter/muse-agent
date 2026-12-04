# Muse Agent

A small local file manager and shell that lets the [Muse](https://chromewebstore.google.com/detail/muse-from-meta/jnakhhjmpmoohbjgfccbccfoifnmbdjd) browser agent work inside one folder on your computer. You can use the page yourself too: browse, edit, upload, zip, unzip, move, copy, delete and run commands.

It is a PHP server and a plain HTML, CSS and JavaScript page. No build step, no account, no installer.

Created by **Ahmed Emad**, [github.com/sm3rter](https://github.com/sm3rter).

Free for non-commercial use only. See [LICENSE](LICENSE). Muse Agent is an independent project and is not affiliated with the makers of the Muse extension.

## Start (Windows 10 or 11, 64 bit)

1. Unzip the folder anywhere. A USB drive works too.
2. Double-click `MuseAgent.exe`.
3. Your browser opens http://localhost:8080. There is no black window, Muse Agent runs in the background. If the Muse extension is not installed, a box offers to open its page (asked once).

To stop the server, start `MuseAgent.exe` again. A box asks: Yes stops the running server, No opens the page, Cancel does nothing. Errors and warnings also appear in boxes.

If you prefer the black window, set `window=show` in `config.txt`. Then closing that window stops the server.

The program file can be renamed to anything, for example `launcher.exe`. Keep it next to the `app` folder and `config.txt`.

No setup questions are asked. PHP 8 is already inside `app\php`, so nothing needs to be installed and no internet connection is needed.

## Portable

Muse Agent writes only inside its own folder and inside the controlled folder. It does not write to Documents, AppData, the registry or the system temp folder, and it keeps no absolute paths. You can move or copy the whole folder to another drive or another computer.

- Logs go to `app\logs`.
- Temporary files go to `app\tmp`.
- The controlled folder is `workspace` next to the program unless you choose another one in `config.txt`.

## Settings

All settings are in `config.txt`, next to the program. Each line is `name=value`. Change a value, save, and start the program again.

- `folder` is the controlled folder, the only place Muse can work in. Leave it empty to use the `workspace` folder next to the program. A full path such as `D:\Projects` works. A relative path is counted from the program folder. Variables such as `%USERPROFILE%\Projects` are expanded.
- `port` is the server port. The default is 8080. Keep 8080 if you use the Muse extension, because it expects that port.
- `network` is `on` or `off`. It allows or blocks downloads and uploads from terminal commands. The default is `off`. A change takes effect on the next command, without a restart.
- `browser` is `auto` (Chrome if installed, otherwise the default browser), `default`, `none` (do not open a browser), or the full path of a browser program.
- `window` is `hidden` (default) or `show`. `hidden` runs without any window, as described above. `show` opens the black window with the status lines.

Example:

```
folder=D:\Projects\site
port=8080
network=off
browser=auto
window=hidden
```

## If PHP is missing

The release already contains PHP. If `app\php` is deleted or broken, the program looks for PHP 8 with the zip extension in your PATH. If none is found, it runs `app\setup.ps1`, which downloads a portable PHP from windows.php.net into `app\php` (about 30 MB, SHA256 checked, no admin rights, nothing installed system wide). A console window shows the download progress, even with `window=hidden`. This is the only time an internet connection is used.

## Linux and macOS

Not packaged, but the server runs there with PHP 8 and the zip extension. From the project folder:

```
MUSE_ROOT=/path/to/folder MUSE_PORT=8080 php -S 127.0.0.1:8080 -t app app/server.php
```

Without `MUSE_ROOT` the server reads the folder from `config.txt`.

## Security: read this first

Muse Agent gives a web page, and the agent driving it, the power to read, change and delete files and to run commands. Know what protects you and what does not.

What it does:

- Listens on `127.0.0.1` only and refuses any request whose Host is not `localhost` or `127.0.0.1` on its port, which blocks DNS rebinding. Cross-site requests and writes without the custom header are refused. The page cannot be framed by other sites.
- Every file path is resolved with `realpath()` and must stay inside the controlled folder. Parent folder paths, absolute paths, links that point outside, broken links that point outside and zip entries that climb out (zip slip) are refused.
- The Muse Agent folder is protected from changes when it sits inside the controlled folder, including `config.txt`.
- Actions are written to `app\logs`, one JSON lines file per day.

What it does not do:

- There is no password or key. Any program running on your computer, including programs of other users on a shared machine, can call the API.
- The terminal check is a text filter, not a sandbox. It blocks commands that name paths outside the folder, system commands and, by default, network tools. A program you run inside the folder (`python -c`, `node -e`, a script) can still do anything your Windows account can do.
- Delete, rename and create run immediately, with no confirmation and no trash. Deletion is permanent.
- There are no limits on file size, command time or output.

Recommended: use a dedicated folder, run it from a limited (non-admin) Windows account, keep `network` off, do not forward or expose the port, and use the terminal only for projects you trust. The program warns when it runs as administrator. For real isolation use a separate account or a virtual machine.

## Features

- Files: browse, create, edit, rename, move, copy, delete, upload (button, drag and drop, or paste text or Base64), preview images, video, audio and PDF.
- Batch: tick rows (shift+click for a range) and Zip, Download ZIP, Unzip, Move, Copy or Delete in one go.
- ZIP: zip any file or folder, unzip any zip. Zipping a folder skips every `node_modules` folder and every `out` folder next to one, unless you select them yourself or pass `all`.
- Terminal: PowerShell (5.1) and CMD, run from the open folder and kept inside the controlled folder. `folderAPI.info()` reports the shells, their notes and whether network is on.
- Log: every action with time, actor (`ui` or `muse`), path, result and duration.
- Muse: `window.folderAPI` for the agent, with instructions in [app/MUSE.md](app/MUSE.md). Edit that file to change how Muse behaves. If `folderAPI` is not reachable from the extension context, use `window.postMessage({ type: 'muse:call', id, method, args }, '*')` and read the reply of type `muse:result`.
- No browser popups: no alert, confirm, prompt or file picker dialogs. Everything shows in the page.
- Video: ranges are served in 4 MB pieces, so pausing a video never blocks the page (PHP's built-in server on Windows answers one request at a time).

## Layout

```
MuseAgent.exe        start here, can be renamed
config.txt           settings
workspace/           default controlled folder, created on first start
app/
  server.php         server, path protection, terminal guard, logger
  setup.ps1          downloads PHP when it is missing
  MUSE.md            instructions for Muse
  ui/                index.html, app.css, app.js, muse.ico
  php/               portable PHP 8
  logs/              action log, created at run time
  tmp/               temporary files, created at run time
tests/smoke.php      end-to-end test of the server
```

## Development

```
php -l app/server.php
php tests/smoke.php
```

The smoke test starts the real server on a free port with temporary folders inside `tests\tmp` and checks files, upload, zip, zip slip, links, path protection, protection of the application folder, video ranges, the terminal and the log.

## License

Non-commercial, see [LICENSE](LICENSE). Copyright (c) 2026 Ahmed Emad, [github.com/sm3rter](https://github.com/sm3rter).
