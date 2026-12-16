# UptimeRobot plugin for OpenPanel

Adds a **Monitoring** page to the OpenPanel user panel (2.0.35 or newer). The user connects their own [UptimeRobot](https://uptimerobot.com/) account with one click, then turns monitoring on or off per domain.

![Monitoring page](screenshot.jpg)

![Connecting an account](screenshot-connect.jpg)

- **On** creates an HTTP(S) monitor for `https://<domain>` (or `http://`) in UptimeRobot that notifies all the account's active alert contacts, as a monitor made on the dashboard does (over the API nobody is notified unless contacts are named). If a monitor for that address already exists, it's shown here instead of creating a second one.
- **Off** asks first, then deletes the monitor, which frees a slot in the plan's monitor limit (paused monitors would still count). When the limit is reached the page says so and the switches for new sites are disabled. A monitor made by hand on the UptimeRobot dashboard is never deleted from here.
- A domain that a dashboard monitor already watches shows as on, marked **Made in UptimeRobot**, with its status and link. Matching goes by host, so `https://www.example.com/health.php` counts for `example.com`. Its switch is locked. **Manage here** hands it to the page unchanged: from then on its switch deletes it and Reset works on it.
- **Reset** starts a site's history over: it deletes the monitor and makes a new one with the same address, type (HTTP or keyword), keyword, interval and timeout, notifying all active alert contacts. With the sign-in it also copies the method (GET or HEAD), redirects, SSL check, accepted status codes, tags and expiry reminders. Past checks, incidents and uptime are gone. Only for monitors the page manages. A monitor with custom headers or a request body is refused, since those can't be read back. The settings are saved before the delete: if UptimeRobot can't make the new monitor right then (a rate limit), turning the site on again makes it from them.
- Each monitored site shows its status (Up, Down, Seems down, Paused, Pending) its uptime for 24 hours, 7 days and 30 days, and the last 24 hours as one bar an hour (red when the site was down in that hour, grey before the monitor existed), with a link to the monitor in UptimeRobot. Alerts, check intervals and status pages are set up on the UptimeRobot dashboard.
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

## Connecting an account

The user needs an UptimeRobot account; the free plan has 50 monitors checked every 5 minutes. There are two ways to connect it:

- **Connect with UptimeRobot** (the default). The user signs in on uptimerobot.com, sees "OpenPanel Monitoring wants to access your UptimeRobot account" with the panel's address, picks **Full access** and is sent back to the page. Nothing to copy. If they pick Read-only, the plugin revokes the sign-in and asks again.
- **Use an API key instead**. The user pastes the **Main API key** from **Integrations & API > API**. Read-only and monitor-specific keys are refused, since they can't create or delete monitors.

Both show uptime for 24 hours, 7 days and 30 days. With a key the figures come straight from UptimeRobot. The sign-in only works with UptimeRobot's MCP server, which has no per-monitor uptime figures, so the plugin works them out from the downtime incidents of the last 30 days, over the part of each window the monitor existed. That is how UptimeRobot counts too, and the figures match its dashboard. Each monitor's creation date is looked up once (three per page load) and kept; until then its cells show "-". The incident list is reused for a minute, to stay under the rate limit.

**Disconnect** revokes the sign-in at UptimeRobot; with a key it deletes the saved key. Either way the monitors stay in UptimeRobot. UptimeRobot has no dashboard screen for connected apps: a sign-in that was never disconnected here ends when the user changes their UptimeRobot password.

## Privacy

Nothing is sent anywhere until the user connects their own account, and the admin has to install the plugin and add it to a plan first. The names of domains whose switch is on are sent to UptimeRobot (uptimerobot.com), which then checks those sites from its own servers. Nothing is sent for domains that stay off. The connect form says so.

## How it works

Plugins can only run commands in the user's own containers, so every action is a short PHP script run with `php -r` in the user's default PHP container (`{php}`). The domain list comes from the web server's vhost folder (`{webserver}`), so nginx, OpenResty, Apache, LiteSpeed and OpenLiteSpeed all work.

| action | params | does |
|---|---|---|
| `domains` | none | lists the vhost folders of the web server |
| `status` | none | is an account connected, and how (sign-in or key), the email and how many monitors are used of the limit |
| `oauth_start` | `redirect_uri` | registers the panel with UptimeRobot (once per address) and returns the sign-in URL, with PKCE and a state value |
| `oauth_finish` | `code`, `state` | checks the state and swaps the code for tokens; refused after 15 minutes |
| `connect` | `api_key` | checks the key with UptimeRobot and saves it only if it can create monitors |
| `disconnect` | none | revokes the sign-in or deletes the saved key; the monitors stay in UptimeRobot |
| `list` | none | every monitor on the account: the ones this plugin manages, and the rest with the host they watch, with status and uptime |
| `enable` | `domain`, `scheme` | creates a monitor, or adopts an existing one for the same URL |
| `disable` | `monitor_id` | deletes a monitor the plugin created; an adopted one is only taken off the list |
| `forget` | `monitor_id` | takes a monitor off the list and leaves it in UptimeRobot (the **Keep** button) |
| `reset` | `monitor_id` | deletes a managed monitor and makes it again with the same settings |
| `takeover` | `domain`, `monitor_id` | **Manage here**: a dashboard monitor whose host is the domain becomes managed by the page |

The key or the sign-in tokens, and the list of managed monitor IDs, are kept in `/var/www/html/.uptimerobot/config.json` (folder `0700`, file `0600`), the user's home, outside every document root. Writes go through a new temp file and `rename`, and the scripts refuse to read or write through a symlink. The plugin only touches monitors whose IDs are in that file.

Keys, tokens and sign-in codes are never printed: not in the page, not in action output, not in errors. Every action exits 0 and reports errors in its JSON, because the panel logs the full command line of an action that exits non-zero, and `connect` and `oauth_finish` have a secret on theirs. The page removes the sign-in code from the address bar as soon as it loads.

### Which UptimeRobot API

- **Sign-in:** OAuth with dynamic client registration and PKCE at `https://mcp.uptimerobot.com/mcp/oauth/`. Those tokens only work on UptimeRobot's MCP server (`https://mcp.uptimerobot.com/mcp`), so the plugin calls its tools (`get-user`, `list-monitors`, `create-monitor`, `delete-monitor`) over plain JSON-RPC. Access tokens last an hour; refresh tokens work once, so each new one is saved under the lock before anything else happens.
- **API key:** API v2 (`https://api.uptimerobot.com/v2/`). v3 is newer, but it has no call that returns uptime for many monitors at once: the page would need three requests per monitor, and the free plan allows 10 requests a minute. v2 returns everything in one `getMonitors` call. v2 is documented as legacy with no end date announced. The one v3 call is the read-only key check in `connect`: it tries to edit monitor 0, which doesn't exist, and a read-only key gets error `003-001` before UptimeRobot looks for the monitor.

Both count against the same UptimeRobot rate limit (10 requests a minute on the free plan). A page load uses two with a key and three with the sign-in, plus up to three more on the first loads while the monitors' creation dates are looked up. A switch or a Reset uses three to five. The requests carry their own User-Agent, because UptimeRobot's Cloudflare refuses some clients without one.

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
