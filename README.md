# Unraid Apps Update Helper
This is an Unraid plugin showing detailed version information for your Docker containers and lets you update them
straight from the Docker tab or automatically at night, with an optional appdata backup that you can restore later.

A table compares each container's installed version with the newest one in its registry and classifies the update as
Major, Minor, Patch or Build. When an update is available, use Update to install it right away, or Backup & Update to
first stop the container and archive its appdata. The backup destination is configured under Settings > App Update Helper.
Backup & Update All does this for every container with a minor, patch or build update, one by one in start order.
Nightly backup & update (off by default) backs up every running container at a random time between 03:00 and 06:00
and, on the days you choose, installs its build, patch and minor updates once they were released a set number of days
ago (2, 4 and 7 by default); major updates are never installed automatically. All containers are stopped first and
started again afterwards in start order; containers that weren't running are left alone.
Backup archives a container's appdata on its own, without updating it.
Restore brings a backup back: the appdata is replaced (the current folders are kept with a .pre-restore suffix) and
the container is recreated with the image it ran when the backup was made, pulled again by its registry digest.
Some apps get their own handling. For OpenCloud, backups keep its extended attributes, and before an update the new
version checks the config: changes it needs are applied to opencloud.yaml automatically and raise an alert, and the
update is skipped if they don't apply.


## Installation
1. In the Unraid WebGUI, go to **Plugins → Install Plugin**.
2. Paste the following URL into the "Plugin URL" field:
   ```
   https://raw.githubusercontent.com/MarkHaakman/unraid-apps-update-helper/main/plugin/app-update-helper.plg
   ```
3. Click **Install**.

Unraid's plugin manager will periodically check this same URL for updates, so there's no need to reinstall for future releases.

## AI disclosure
This project is written entirely by AI (Claude, by Anthropic). The code has not been entirely reviewed by a human.

## Plugin template
This plugin is created using [unraid-plugin-template](https://github.com/dkaser/unraid-plugin-template).