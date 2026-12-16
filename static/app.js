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
    domains: [],
    monitors: [],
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

    async init() {
      try {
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
        return;
      }
      await this.reloadList();
    },

    // the free plan allows 10 API requests a minute, so a switch only reloads the list, not the account
    async reloadList() {
      const [, list] = await Promise.all([this.loadDomains(), this.must('list')]);
      this.monitors = list.monitors || [];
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

    pct(m, period) {
      const v = m && m.uptime ? m.uptime[period] : null;
      if (v === null || v === undefined) return m ? '-' : '';
      return (v >= 100 ? '100' : v.toFixed(2)) + '%';
    },

    say(msg) {
      this.message = msg;
      this.error = '';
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
      if (!confirm('Disconnect UptimeRobot? The saved key is deleted from this account.' +
          (n ? ' The ' + n + ' monitor(s) stay in UptimeRobot and keep running; delete them there if you no longer need them.' : ''))) return;
      this.busy = true;
      this.error = this.message = '';
      try {
        await this.must('disconnect');
        await this.refresh();
        this.say(n ? 'Disconnected. Your monitors are still in UptimeRobot.' : 'Disconnected.');
      } catch (e) {
        this.error = e.message;
      }
      this.busy = false;
    },

    async toggle(domain) {
      if (!UR_DOMAIN_RE.test(domain)) { this.error = 'Invalid domain: ' + domain; return; }
      const m = this.monitorOf(domain);
      if (m && m.adopted && !confirm('This monitor was made in UptimeRobot, not here. Turning it off only takes it off this page, the monitor keeps running in UptimeRobot.')) return;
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
          this.say(r.adopted ? 'UptimeRobot already had a monitor for ' + scheme + '://' + domain + ', it is shown here now.' : 'Monitoring ' + scheme + '://' + domain + '. The first check runs within a few minutes.');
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

    async remove(m) {
      if (!UR_ID_RE.test(String(m.id))) return;
      if (!m.adopted && !confirm('Delete the monitor for ' + (m.url || m.domain) + ' in UptimeRobot?')) return;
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
