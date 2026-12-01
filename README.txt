Muse Agent
==========

1) Run run.bat. It checks what the tool needs and installs anything missing by itself:
   - PHP 8 with the zip extension: if it is not in PATH or has no zip, a portable PHP is downloaded from windows.php.net
     into the app\php folder (SHA256 checked, no admin needed, nothing is installed system-wide).
   - Microsoft Visual C++ runtime (needed by PHP): installed only if PHP does not start. Windows asks you to approve it.
   - proc_open (for the terminal): enabled for the tool automatically if php.ini disables it.
   Needs an internet connection only when something is missing. Delete the app\php folder to force a fresh download.
   The check runs on the first run only. The result is saved in Documents\Muse AI Agent\userconfig\deps.cfg and later runs skip it.
   The Muse extension check is saved once the extension is found, until then it is repeated on each run.
   To check everything again run: run.bat recheck (it also runs by itself if PHP can no longer be found).
2) On first run it asks for the folder Muse is allowed to work in. The path is saved in app\config.txt. To change it run: run.bat reset
3) If the Muse extension is not installed, run.bat prints its Chrome Web Store link (Ctrl+Click to open it, nothing opens by itself).
   On the first run it waits: install the extension, then press Enter in the window to continue.
4) The UI is at http://localhost:8080

Files
  run.bat                       start here
  Muse Agent.lnk                shortcut with the Muse icon, created by run.bat on the first run (delete it to create it again)
  app/server.php                server, protection and logger
  app/setup.ps1                 downloads missing dependencies, called by run.bat
  app/php/                      PHP (bundled, or downloaded by run.bat only when needed)
  app/ui/                       the UI (index.html, app.css, app.js, muse.ico), English
  app/MUSE.md                   Muse instructions (permissions, apply changes directly, API). Edit this file to change how Muse behaves
  app/logs/                     log of every action, one JSON-lines file per day
  app/config.txt                the controlled folder, created on the first run

No browser popups
  The page never shows alert, confirm, prompt, popups, file pickers or leave-page warnings.
  Everything appears inside the UI (status bar and toasts). Toasts stay until clicked.
  Upload from the Upload tab (name + content, text or Base64), by drag and drop, or with folderAPI.upload.
  Delete, rename and create run immediately with no confirmation.

No limits
  No limit on file size to read or edit, upload size, unzip size, command length, command output, command time, or log length.
  run.bat sets PHP limits to unlimited (post_max_size=0, memory_limit=-1, upload_max_filesize=1000G, max_file_uploads=1000000).
  Commands have no timeout unless you pass one (folderAPI.exec timeout, in seconds).
  Note: PHP's built-in server handles one request at a time on Windows, so a command that never ends blocks the whole page until it finishes.
  Commands cannot read keyboard input (stdin is closed), so prompts that wait for input end right away.

Terminal
  PowerShell and CMD run from the currently open folder and are locked inside the working folder.
  Any command that touches a path outside it, or system commands (registry, services, shutdown, etc.), is blocked with the reason.
  The check is on the command text before running. It is strong protection but not an OS-level sandbox.
  For full isolation run the project under a limited Windows account.

Network
  Commands that download or upload (Invoke-WebRequest, curl, wget, ssh and similar) are blocked by default.
  run.bat network on allows them, run.bat network off blocks them again. The setting is the file app\network.on, which the agent cannot change.
  This is a text check like the rest of the terminal protection. Package managers (npm, pip, git) and programs the project runs still reach the internet.

Shells
  The terminal has PowerShell (Windows PowerShell 5.1, the default) and CMD. PowerShell 5.1 does not support && or ||, the server answers with a clear error when a PowerShell command uses them.
  folderAPI.info() tells Muse which shells exist, notes about each one, and whether network is on.

Administrator
  run.bat warns when it runs as administrator, because commands then get admin rights. Use a limited Windows account.

ZIP
  Zip any file or folder inside the path and unzip any zip inside it, from the UI or folderAPI.
  Zipping a folder skips every node_modules folder and every out folder that sits next to a node_modules folder.
  Selecting node_modules or out yourself and zipping it includes it completely.

Batch
  Tick any rows (shift+click selects a range, the top checkbox selects all). A bar appears with:
  Zip (one zip of the selection), Download ZIP, Unzip, Move, Copy, Delete. Move and Copy use the Destination folder box.
  The same is available to Muse as folderAPI.batch(action, paths, options).

Muse
  folderAPI is available on window. The Muse tab has the full instructions and a copy button.
  Muse asks the user for their language first, then acts without asking for permission.
  If folderAPI is not reachable from the extension context, use window.postMessage with type muse:call and read the reply of type muse:result.

Tip: keep the muse-agent folder outside the working folder. If it is inside, the server protects it from any change.
