// UptimeRobot: every change goes through the plugin's actions, the panel checks the user, the plan and each param first
const UR_DOMAIN_RE = /^[a-z0-9]([a-z0-9.-]{0,251}[a-z0-9])?$/;
const UR_KEY_RE = /^[A-Za-z0-9_-]{10,128}$/;
const UR_ID_RE = /^[0-9]{1,15}$/;

function uptimeRobot(actionBase) {
  return {
    loading: true,
    busy: false,
    account: { connected: false },
    key: '',
    showKey: false,
    uptime: false, // show the uptime columns
    domains: [],
    monitors: [],
    others: [],    // monitors made on the UptimeRobot dashboard, with the host they watch
    unfinished: [], // domains whose Reset deleted the monitor and could not make the new one
    dialog: null,  // the open confirm dialog: {title, text, ok, danger}
    schemes: {},   // domain -> https or http, for sites that are off
    pending: {},   // domain -> true while its switch is working
    message: '',
    error: '',

    async run(action, params) {
      let resp;
      try {
        resp = await fetch(actionBase + action, {
          method: 'POST',
          headers: { 'X-CSRF-Token': csrf_token, 'Content-Type': 'application/x-www-form-urlencoded' },
          body: new URLSearchParams(params || {}),
        });
      } catch (e) {
        return { ok: false, error: 'Could not reach the panel.' };
      }
      const data = await resp.json().catch(() => ({ ok: false, error: 'Unexpected response (' + resp.status + ')' }));
      if (!resp.ok && !data.error) data.error = 'Request failed (' + resp.status + ')';
      return data;
    },

    // the PHP actions always answer with a JSON object that has ok and, when it failed, error
    async must(action, params) {
      const data = await this.run(action, params);
      const j = data.json;
      if (data.ok && j && j.ok) return j;
      if (j && j.error) throw new Error(j.error);
      throw new Error(data.error || (data.output || '').trim() || 'The command failed.');
    },

    // an in-page confirm dialog instead of the browser's: resolves true for the main button
    ask(opts) {
      if (this.dialog) this.answer(false);
      return new Promise(resolve => {
        this.dialog = { title: opts.title || '', text: opts.text || '', ok: opts.ok || 'OK', danger: !!opts.danger, resolve };
        this.$nextTick(() => { const b = this.$refs.dialogOk; if (b) b.focus(); });
      });
    },

    answer(yes) {
      const d = this.dialog;
      this.dialog = null;
      if (d) d.resolve(!!yes);
    },

    async init() {
      try {
        await this.finishSignIn();
        await this.refresh();
      } catch (e) {
        this.error = e.message;
      }
      this.loading = false;
    },

    async refresh() {
      this.account = await this.must('status');
      if (!this.account.connected) {
        this.monitors = [];
        this.others = [];
        this.unfinished = [];
        return;
      }
      await this.reloadList();
    },

    // the free plan allows 10 API requests a minute, so a switch only reloads the list, not the account
    async reloadList() {
      const [, list] = await Promise.all([this.loadDomains(), this.must('list')]);
      this.monitors = list.monitors || [];
      this.others = list.others || [];
      this.unfinished = list.unfinished || [];
      this.uptime = !!list.uptime;
    },

    used(delta) {
      if (this.account.monitor_limit) this.account.monitors_used = Math.max(0, (this.account.monitors_used || 0) + delta);
    },

    async loadDomains() {
      const data = await this.run('domains');
      if (data.error && !data.output) throw new Error(data.error);
      // ls prints "folder:" before the files of each folder that exists
      let current = '';
      const files = {};
      for (const line of (data.output || '').split('\n')) {
        const header = line.match(/^(\/\S+):$/);
        if (header) { current = header[1]; files[current] = []; continue; }
        if (current && line.trim()) files[current].push(line.trim());
      }
      let names = [];
      if (files['/etc/nginx/conf.d']) names = files['/etc/nginx/conf.d'].filter(f => f.endsWith('.conf')).map(f => f.slice(0, -5));
      else if (files['/etc/httpd/conf.d']) names = files['/etc/httpd/conf.d'].filter(f => f.endsWith('.conf')).map(f => f.slice(0, -5));
      else if (files['/usr/local/lsws/conf/vhosts']) names = files['/usr/local/lsws/conf/vhosts'];
      else throw new Error('Could not read the domains of this account. Is the web server running?');
      this.domains = [...new Set(names.filter(d => d.includes('.') && !d.includes('..') && UR_DOMAIN_RE.test(d)))].sort();
      for (const d of this.domains) if (!this.schemes[d]) this.schemes[d] = 'https';
    },

    monitorOf(domain) {
      return this.monitors.find(m => m.domain === domain) || null;
    },

    // dashboard monitors that watch this domain (any path, with or without www.)
    external(domain) {
      return this.others.filter(m => m.host === domain);
    },

    // what the row shows: the plugin's monitor, else the first dashboard monitor for the domain
    shown(domain) {
      return this.monitorOf(domain) || this.external(domain)[0] || null;
    },

    pathOf(m) {
      try { const u = new URL(m.url); return (u.port ? ':' + u.port : '') + (u.pathname === '/' ? '' : u.pathname); } catch (e) { return ''; }
    },

    // on because of a monitor made on the dashboard: the switch can't change it
    locked(domain) {
      return !this.monitorOf(domain) && this.external(domain).length > 0;
    },

    // monitors whose domain is not on the account anymore; never deleted on their own,
    // a domain can be missing for a moment while the web server is switched
    leftovers() {
      return this.monitors.filter(m => !this.domains.includes(m.domain));
    },

    limitReached() {
      return !!this.account.monitor_limit && this.account.monitors_used >= this.account.monitor_limit;
    },

    statusKey(s) {
      return { 0: 'paused', 1: 'pending', 2: 'up', 8: 'seems', 9: 'down' }[s] || 'pending';
    },

    // the last 24 hours, one bar an hour: "u" up, "d" down in that hour, "n" no data
    barsOf(m) {
      const b = m && m.uptime && typeof m.uptime.bars === 'string' ? m.uptime.bars : '';
      return /^[udn]{24}$/.test(b) ? b : '';
    },

    barsTitle(m) {
      const n = (this.barsOf(m).match(/d/g) || []).length;
      return n ? 'Down in ' + n + (n === 1 ? ' hour' : ' hours') + ' of the last 24' : 'Up every hour of the last 24';
    },

    pct(m, period) {
      const v = m && m.uptime ? m.uptime[period] : null;
      if (v === null || v === undefined) return m ? '-' : '';
      return (v >= 100 ? '100' : v.toFixed(2)) + '%';
    },

    say(msg) {
      this.message = msg;
      this.error = '';
    },

    // "Connect with UptimeRobot": the user signs in on uptimerobot.com and comes back to this page with a code
    async signIn() {
      this.busy = true;
      this.error = this.message = '';
      try {
        const r = await this.must('oauth_start', { redirect_uri: location.origin + location.pathname.replace(/\/+$/, '') });
        if (!/^https:\/\/mcp\.uptimerobot\.com\//.test(r.url || '')) throw new Error('UptimeRobot did not return a sign-in address.');
        location.href = r.url;
        return; // the page is leaving
      } catch (e) {
        this.error = e.message;
      }
      this.busy = false;
    },

    async finishSignIn() {
      const q = new URLSearchParams(location.search);
      if (!q.has('code') && !q.has('error')) return;
      // take the code out of the address bar and the history right away
      history.replaceState(null, '', location.pathname);
      if (q.get('error')) {
        this.error = q.get('error') === 'access_denied'
          ? 'The UptimeRobot sign-in was cancelled. Nothing was connected.'
          : 'UptimeRobot did not finish the sign-in: ' + (q.get('error_description') || q.get('error'));
        return;
      }
      try {
        const r = await this.must('oauth_finish', { code: q.get('code') || '', state: q.get('state') || '' });
        this.say('Connected' + (r.email ? ' as ' + r.email : '') + '. Turn on the sites you want to monitor.');
      } catch (e) {
        this.error = e.message;
      }
    },

    async connect() {
      const key = this.key.trim();
      if (!UR_KEY_RE.test(key)) {
        this.error = 'That does not look like an UptimeRobot API key: it should be 10 to 128 letters, digits, - or _.';
        return;
      }
      this.busy = true;
      this.error = this.message = '';
      try {
        await this.must('connect', { api_key: key });
        this.key = '';
        await this.refresh();
        this.say('Connected. Turn on the sites you want to monitor.');
      } catch (e) {
        this.error = e.message;
      }
      this.busy = false;
    },

    async disconnect() {
      const n = this.monitors.length;
      if (!await this.ask({
        title: 'Disconnect UptimeRobot?',
        text: (this.account.auth === 'oauth' ? 'This panel loses access to your UptimeRobot account.' : 'The saved key is deleted from this account.') +
          (n ? ' The ' + n + (n === 1 ? ' monitor stays' : ' monitors stay') + ' in UptimeRobot and keep running; delete them there if you no longer need them.' : ''),
        ok: 'Disconnect',
        danger: true,
      })) return;
      this.busy = true;
      this.error = this.message = '';
      try {
        const r = await this.must('disconnect');
        await this.refresh();
        this.say((n ? 'Disconnected. Your monitors are still in UptimeRobot.' : 'Disconnected.') +
          (r.revoked === false ? ' UptimeRobot did not confirm that the sign-in was revoked; change your UptimeRobot password to end it for sure.' : ''));
      } catch (e) {
        this.error = e.message;
      }
      this.busy = false;
    },

    async toggle(domain) {
      if (!UR_DOMAIN_RE.test(domain)) { this.error = 'Invalid domain: ' + domain; return; }
      if (this.locked(domain)) return;
      const m = this.monitorOf(domain);
      if (m && m.adopted && !await this.ask({
        title: 'Turn off ' + domain + '?',
        text: 'This monitor was made in UptimeRobot, not here. Turning it off hands it back to the UptimeRobot dashboard: it keeps running and still counts toward your monitor limit. To delete it and free the slot, click Manage here first, then turn the site off.',
        ok: 'Turn off',
      })) return;
      if (m && !m.adopted && !await this.ask({
        title: 'Turn off ' + domain + '?',
        text: 'The monitor for ' + m.url + ' is deleted in UptimeRobot, with its checks, incidents and uptime history. That frees a slot in your monitor limit.',
        ok: 'Turn off and delete',
        danger: true,
      })) return;
      this.pending[domain] = true;
      this.busy = true;
      this.error = this.message = '';
      try {
        if (m) {
          const r = await this.must('disable', { monitor_id: String(m.id) });
          if (r.deleted) this.used(-1);
          this.say(r.deleted ? 'Monitoring stopped for ' + domain + ', its monitor is deleted.' : domain + ' is off this page, its monitor stays in UptimeRobot.');
        } else {
          const scheme = this.schemes[domain] === 'http' ? 'http' : 'https';
          const r = await this.must('enable', { domain, scheme });
          if (!r.adopted) this.used(1);
          this.say(r.restored ? 'The monitor for ' + domain + ' is made again with its saved settings.' + (r.basic ? ' UptimeRobot refused some of them: check the method, status codes and tags on the dashboard.' : '')
            : r.adopted ? 'UptimeRobot already had a monitor for ' + scheme + '://' + domain + ', it is shown here now.'
            : 'Monitoring ' + scheme + '://' + domain + '. The first check runs within a few minutes.');
        }
      } catch (e) {
        this.error = e.message;
      }
      try {
        await this.reloadList();
      } catch (e) {
        this.error = this.error || e.message;
      }
      this.pending[domain] = false;
      this.busy = false;
    },

    // runs one row action with the row marked busy, then reloads the list
    async rowAction(domain, fn) {
      this.pending[domain] = true;
      this.busy = true;
      this.error = this.message = '';
      try {
        await fn();
      } catch (e) {
        this.error = e.message;
      }
      try {
        await this.reloadList();
      } catch (e) {
        this.error = this.error || e.message;
      }
      this.pending[domain] = false;
      this.busy = false;
    },

    // a dashboard monitor (locked or adopted) becomes managed here, unchanged
    canTakeOver(domain) {
      const m = this.monitorOf(domain);
      return m ? !!m.adopted : this.locked(domain);
    },

    async takeOver(domain) {
      const m = this.shown(domain);
      if (!m || !UR_DOMAIN_RE.test(domain) || !UR_ID_RE.test(String(m.id))) return;
      if (!await this.ask({
        title: 'Manage ' + domain + ' here?',
        text: 'The monitor for ' + m.url + ' stays as it is. From now on, turning ' + domain + ' off deletes it in UptimeRobot, and Reset can start its history over.',
        ok: 'Manage here',
      })) return;
      await this.rowAction(domain, async () => {
        await this.must('takeover', { domain, monitor_id: String(m.id) });
        this.say(domain + ' is managed here now.');
      });
    },

    canReset(domain) {
      const m = this.monitorOf(domain);
      return !!m && !m.adopted;
    },

    async reset(domain) {
      const m = this.monitorOf(domain);
      if (!m || m.adopted || !UR_ID_RE.test(String(m.id))) return;
      if (!await this.ask({
        title: 'Reset ' + domain + '?',
        text: 'The monitor is deleted and a new one is made for ' + m.url + ' with the same type, keyword, interval, timeout, status codes and tags. Its past checks, incidents and uptime are gone for good. The new monitor notifies all your active alert contacts; a login, regions and maintenance windows set on the dashboard are not copied.',
        ok: 'Reset',
        danger: true,
      })) return;
      await this.rowAction(domain, async () => {
        const r = await this.must('reset', { monitor_id: String(m.id) });
        this.say('The history of ' + domain + ' starts over. The first check runs within a few minutes.' +
          (r.basic ? ' UptimeRobot refused some of the old settings: check the method, status codes and tags on the dashboard.' : ''));
      });
    },

    async remove(m) {
      if (!UR_ID_RE.test(String(m.id))) return;
      if (!m.adopted && !await this.ask({
        title: 'Delete this monitor?',
        text: 'The monitor for ' + (m.url || m.domain) + ' is deleted in UptimeRobot, with its history.',
        ok: 'Delete',
        danger: true,
      })) return;
      await this.act('disable', m, r => r.deleted ? 'The monitor for ' + m.domain + ' is deleted.' : m.domain + ' is off this page, its monitor stays in UptimeRobot.');
    },

    async keep(m) {
      if (!UR_ID_RE.test(String(m.id))) return;
      await this.act('forget', m, () => 'The monitor for ' + m.domain + ' stays in UptimeRobot and is no longer shown here.');
    },

    async act(action, m, done) {
      this.busy = true;
      this.error = this.message = '';
      try {
        const r = await this.must(action, { monitor_id: String(m.id) });
        if (r.deleted) this.used(-1);
        this.say(done(r));
      } catch (e) {
        this.error = e.message;
      }
      try {
        await this.reloadList();
      } catch (e) {
        this.error = this.error || e.message;
      }
      this.busy = false;
    },
  };
}
