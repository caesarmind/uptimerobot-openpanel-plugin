# UptimeRobot plugin for OpenPanel

Adds a **Monitoring** page to the OpenPanel user panel (2.0.35 or newer). The user connects their own [UptimeRobot](https://uptimerobot.com/) account once, then turns monitoring on or off per domain.

![Monitoring page](screenshot.jpg)

- **On** creates an HTTP(S) monitor for `https://<domain>` (or `http://`) in UptimeRobot. If a monitor for that address already exists, it's shown here instead of creating a second one.
- **Off** deletes the monitor. A monitor made by hand on the UptimeRobot dashboard is never deleted from here: turning it off only takes it off this page.
- Each monitored site shows its status (Up, Down, Seems down, Paused, Pending) and its uptime for 24 hours, 7 days and 30 days, with a link to the monitor in UptimeRobot. Alerts, check intervals and status pages are set up on the UptimeRobot dashboard.
- When a monitored domain is deleted from the account, the page lists it under "Domains that no longer exist" with **Delete monitor** and **Keep**. Nothing is deleted on its own, since a domain can be missing for a moment while the web server is switched.

## Install

From OpenAdmin: **Settings > Modules > Add plugin**, once the plugin is in [plugins.yml](https://github.com/stefanpejcic/openpanel-configuration/blob/main/openpanel/plugins/plugins.yml). Then add `uptimerobot` to the feature set of each plan that should get it (**Hosting plans > Feature manager**).

By hand on the server:

```bash
git clone https://github.com/caesarmind/uptimerobot-openpanel-plugin /etc/openpanel/openpanel/plugins/uptimerobot
# add uptimerobot to enabled_modules= in /etc/openpanel/openpanel/conf/openpanel.config
# add uptimerobot on its own line to /etc/openpanel/openpanel/features/<set>.txt for each plan
podman restart openpanel
```

## What the user needs

An UptimeRobot account (the free plan has 50 monitors at a 5 minute interval) and its **Main API key**: in UptimeRobot, open **Integrations & API**, then **API**. Read-only and monitor-specific keys are refused, since they can't create or delete monitors.

## Privacy

Nothing is sent anywhere until the user enters their own key, and the admin has to install the plugin and add it to a plan first. The names of domains whose switch is on are sent to UptimeRobot (uptimerobot.com), which then checks those sites from its own servers. Nothing is sent for domains that stay off. The connect form says so.

## How it works

Plugins can only run commands in the user's own containers, so every action is a short PHP script run with `php -r` in the user's default PHP container (`{php}`). The domain list comes from the web server's vhost folder (`{webserver}`), so nginx, OpenResty, Apache, LiteSpeed and OpenLiteSpeed all work.

| action | params | does |
|---|---|---|
| `domains` | none | lists the vhost folders of the web server |
| `status` | none | is a key saved, the account email and how many monitors are used of the limit |
| `connect` | `api_key` | checks the key with UptimeRobot and saves it only if it can create monitors |
| `disconnect` | none | deletes the saved key; the monitors stay in UptimeRobot |
| `list` | none | the monitors this plugin manages, with status and uptime |
| `enable` | `domain`, `scheme` | creates a monitor, or adopts an existing one for the same URL |
| `disable` | `monitor_id` | deletes a monitor the plugin created; an adopted one is only taken off the list |
| `forget` | `monitor_id` | takes a monitor off the list and leaves it in UptimeRobot (the **Keep** button) |

The key and the list of managed monitor IDs are kept in `/var/www/html/.uptimerobot/config.json` (folder `0700`, file `0600`), the user's home, outside every document root. Writes go through a new temp file and `rename`, and the scripts refuse to read or write through a symlink. The plugin only touches monitors whose IDs are in that file.

The key is never printed: not in the page, not in action output, not in errors. Every action exits 0 and reports errors in its JSON, because the panel logs the full command line of an action that exits non-zero, and `connect` has the key on its command line.

### Which UptimeRobot API

The plugin uses API v2 (`https://api.uptimerobot.com/v2/`). v3 is newer, but it has no call that returns uptime for many monitors at once: the page would need three requests per monitor, and the free plan allows 10 requests a minute. v2 returns everything in one `getMonitors` call. v2 is documented as legacy with no end date announced. The one v3 call is the read-only key check in `connect`: it tries to edit monitor 0, which doesn't exist, and a read-only key gets error `003-001` before UptimeRobot looks for the monitor.

## Development

Edit the PHP in `src/` (`common.php` goes in front of every action), then rebuild `actions.json`:

```bash
python3 tools/build.py          # write actions.json
python3 tools/build.py --lint   # also run php -l on every action
```

The build fails when a `{word}` in a command has no param. That includes the PHP code itself, because the panel fills placeholders in every argument: write `[0-9][0-9][0-9]` instead of `\d{3}` in a regex.

After changing `readme.txt` or `actions.json`, restart the panel (`podman restart openpanel`). Template and static changes show up right away.

## License

MIT
