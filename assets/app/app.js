/* Online Basketball Coach — application frontend. React via wp.element, no build step.
 * Built on the TC Manager app (opleidingsplan, vaardigheden, oefeningen, trainingen, playbook, planbord). */
(function () {
	'use strict';

	const { createElement: h, Fragment, useState, useEffect, useCallback, useRef, useMemo } = wp.element;
	const i18n = wp.i18n || {};
	/* The product name in texts becomes the name of the site (OBC_CONFIG.brand, the site address by default). */
	const BRAND_KEEP = ['Afbeeldingen worden gedownload van onlinebasketballcoach.nl; die site moet bereikbaar zijn.', 'Oefeningen van onlinebasketballcoach.nl'];
	const brandText = (t) => {
		const b = (window.OBC_CONFIG || {}).brand;
		if (!b || typeof t !== 'string' || t.toLowerCase().indexOf('basketball') < 0) return t;
		return t.split('Online Basketball Coach').join(b).replace(/(^|[^\w/.@-])onlinebasketballcoach\.nl(?![\w/-])/gi, (m, p) => p + b);
	};
	const __ = (s, d) => { const t = i18n.__ ? i18n.__(s, d || 'online-basketball-coach') : s; return BRAND_KEEP.indexOf(s) >= 0 ? t : brandText(t); };
	const sprintf = (f, ...a) => (i18n.sprintf ? i18n.sprintf(f, ...a) : f);
	/** Folder of this script (assets/app/), for files next to it such as the print logo. */
	const APP_DIR = ((document.currentScript && document.currentScript.src) || '').replace(/[^/]*$/, '');
	const CFG = Object.assign({ base: '/obc/v1', user: {}, currentClub: 0, logoutUrl: '' }, window.OBC_CONFIG || {});

	const api = (path, o = {}) => wp.apiFetch({ path: CFG.base + path, method: o.method || 'GET', data: o.data });
	const qs = (o) => {
		const p = Object.keys(o).filter((k) => o[k] !== '' && o[k] != null).map((k) => encodeURIComponent(k) + '=' + encodeURIComponent(o[k]));
		return p.length ? '?' + p.join('&') : '';
	};
	const cx = (...c) => c.filter(Boolean).join(' ');
	const go = (p) => { window.location.hash = '#/' + p; };

	/* ---------------- navigation history ----------------
	 * Every step in the app (a hash) is a history entry with its own id. Per entry we keep where you came from (p),
	 * the page title (t), screen choices such as a tab or filter (s) and the scroll position (y). That lets a back link
	 * return to the screen you came from, and a screen pick up its tab and filters again when you come back to it. */
	const NAV_KEY = 'obc_nav';
	const NAV = (() => {
		let d = null;
		try { d = JSON.parse(window.sessionStorage.getItem(NAV_KEY) || 'null'); } catch (e) { d = null; }
		return d && d.e && typeof d.seq === 'number' ? Object.assign(d, { cur: null }) : { seq: 0, e: {}, cur: null, labels: {} };
	})();
	const navSave = () => {
		const ids = Object.keys(NAV.e).map(Number).sort((x, y) => x - y);
		ids.slice(0, Math.max(0, ids.length - 150)).forEach((id) => { delete NAV.e[id]; });
		try { window.sessionStorage.setItem(NAV_KEY, JSON.stringify({ seq: NAV.seq, e: NAV.e, labels: NAV.labels || {} })); } catch (e) { /* storage off */ }
	};
	const navHash = () => window.location.hash || '#/dashboard';
	// The screen of a hash: its name plus a numeric id (teams/2); sub pages and leerlijn steps belong to the same screen.
	const navScreen = (hh) => { const p = String(hh || '').replace(/^#\/?/, '').split('/'); return (p[0] || 'dashboard') + (/^\d+$/.test(p[1] || '') ? '/' + p[1] : ''); };
	const navStamp = (fromId) => {
		const st = window.history.state;
		// From the menu: a fresh start, without a way back to the screen before.
		if (NAV.fresh) { NAV.fresh = false; fromId = null; }
		if (st && typeof st.obcNav === 'number' && NAV.e[st.obcNav]) {
			NAV.cur = st.obcNav;
			NAV.e[NAV.cur].h = navHash();
			return true;
		}
		NAV.seq += 1;
		NAV.cur = NAV.seq;
		NAV.e[NAV.cur] = { h: navHash(), p: fromId || null };
		try { window.history.replaceState(Object.assign({}, st || {}, { obcNav: NAV.cur }), '', window.location.href); } catch (e) { /* no history */ }
		return false;
	};
	navStamp(null);
	navSave();
	window.addEventListener('hashchange', () => {
		const was = NAV.cur;
		if (was && NAV.e[was]) NAV.e[was].y = NAV.keepY != null ? NAV.keepY : window.scrollY;
		NAV.keepY = null;
		const popped = navStamp(was);
		navSave();
		// Back or forward to a known step: put the scroll position back once the screen has loaded.
		const y = popped ? NAV.e[NAV.cur].y : 0;
		// A new step starts at the top of the page.
		if (!popped && navScreen(NAV.e[NAV.cur].h) !== navScreen(was && NAV.e[was] ? NAV.e[was].h : '')) window.scrollTo(0, 0);
		if (y > 0) [150, 500, 1000, 1800].forEach((ms) => setTimeout(() => { if (Math.abs(window.scrollY - y) > 4 && document.documentElement.scrollHeight >= y + 200) window.scrollTo(0, y); }, ms));
	});
	/** Change the current step's hash without a new history step (a filter, a tab). */
	const navReplace = (hh) => {
		try { window.history.replaceState(Object.assign({}, window.history.state || {}, { tcmNav: NAV.cur }), '', hh); } catch (e) { /* no history */ }
		if (NAV.e[NAV.cur]) NAV.e[NAV.cur].h = hh;
		navSave();
	};
	/** The title of the current step, shown on a back link to it. */
	const navTitle = (t) => { const e = NAV.e[NAV.cur]; if (e && typeof t === 'string' && t && e.t !== t) { e.t = t; navSave(); } };
	const navLabel = (e) => {
		const hh = String(e.h || '').replace(/^#\/?/, '');
		const name = hh.split('/')[0] || 'dashboard';
		const deep = hh.split('/').filter(Boolean).length > 1;
		return (deep && e.t) || (NAV.labels || {})[name] || e.t || __('Terug', 'online-basketball-coach');
	};
	/** The screen you came from (another screen than this one): { h, label, steps } or null. */
	const navOrigin = () => {
		const me = NAV.e[NAV.cur];
		if (!me) return null;
		const here = navScreen(me.h);
		let id = me.p, steps = 1;
		while (id && NAV.e[id] && navScreen(NAV.e[id].h) === here) { id = NAV.e[id].p; steps += 1; }
		const o = id && NAV.e[id];
		return o ? { h: o.h, label: navLabel(o), steps } : null;
	};
	const navBack = (o) => { window.history.go(-o.steps); };
	/** Go to a step of the same screen: back in history when you just came from there, otherwise a new step. */
	const navUp = (p, match) => {
		const me = NAV.e[NAV.cur]; const prev = me && me.p && NAV.e[me.p];
		if (prev && (prev.h === '#/' + p || (match && match(prev.h)))) window.history.back(); else go(p);
	};
	/** useState that belongs to this history step: when you come back to it, the choice is still there. */
	function useBackState(key, init) {
		const at = useRef(NAV.cur);
		const [v, setV] = useState(() => { const e = NAV.e[at.current]; return e && e.s && key in e.s ? e.s[key] : (typeof init === 'function' ? init() : init); });
		const set = useCallback((x) => setV((old) => {
			const nv = typeof x === 'function' ? x(old) : x;
			const e = NAV.e[at.current];
			if (e) { e.s = Object.assign({}, e.s || {}, { [key]: nv }); navSave(); }
			return nv;
		}), [key]);
		return [v, set];
	}


	const L = {
		state: {},
		season: { draft: __('Concept', 'online-basketball-coach'), active: __('Actief', 'online-basketball-coach'), closed: __('Gesloten', 'online-basketball-coach') },
		role: { club_admin: __('Coach', 'online-basketball-coach') },
	};
	const TONE = { draft: 'neutral', active: 'ok', closed: 'neutral' };

	let TZ = 'Europe/Amsterdam';
	const toDate = (s) => (String(s).length <= 10 ? new Date(s + 'T12:00:00Z') : new Date(String(s).replace(' ', 'T') + 'Z'));
	/* Dates as in wp-admin: Settings → General date/time format (PHP format characters). */
	const LOCALE = CFG.locale || 'nl-NL';
	const DATE_FMT = CFG.dateFormat || 'j F Y';
	const TIME_FMT = CFG.timeFormat || 'H:i';
	const nameCache = {};
	const intlName = (opt, d) => { const k = JSON.stringify(opt) + d; if (!(k in nameCache)) { try { nameCache[k] = new Intl.DateTimeFormat(LOCALE, Object.assign({ timeZone: 'UTC' }, opt)).format(new Date(d)); } catch (e) { nameCache[k] = new Intl.DateTimeFormat('nl-NL', Object.assign({ timeZone: 'UTC' }, opt)).format(new Date(d)); } } return nameCache[k]; };
	const dateParts = (v) => {
		const str = String(v);
		if (/^\d{4}-\d{2}-\d{2}$/.test(str)) { const [y, m, d] = str.split('-').map(Number); return { y, m, d, H: 0, i: 0, s: 0 }; }
		const o = {};
		new Intl.DateTimeFormat('en-GB', { timeZone: TZ, year: 'numeric', month: 'numeric', day: 'numeric', hour: 'numeric', minute: 'numeric', second: 'numeric', hourCycle: 'h23' }).formatToParts(toDate(str)).forEach((p) => { o[p.type] = p.value; });
		return { y: +o.year, m: +o.month, d: +o.day, H: +o.hour % 24, i: +o.minute, s: +o.second };
	};
	const pad2 = (n) => String(n).padStart(2, '0');
	function phpDate(fmt, p) {
		const utc = Date.UTC(p.y, p.m - 1, p.d, 12);
		const w = new Date(utc).getUTCDay();
		const h12 = p.H % 12 || 12;
		const en = LOCALE.indexOf('en') === 0;
		const map = {
			d: () => pad2(p.d), j: () => p.d, D: () => intlName({ weekday: 'short' }, utc), l: () => intlName({ weekday: 'long' }, utc), N: () => w || 7, w: () => w,
			S: () => (en ? (p.d % 10 === 1 && p.d !== 11 ? 'st' : p.d % 10 === 2 && p.d !== 12 ? 'nd' : p.d % 10 === 3 && p.d !== 13 ? 'rd' : 'th') : ''),
			m: () => pad2(p.m), n: () => p.m, M: () => intlName({ month: 'short' }, utc).replace(/\.$/, ''), F: () => intlName({ month: 'long' }, utc),
			Y: () => p.y, y: () => pad2(p.y % 100), H: () => pad2(p.H), G: () => p.H, h: () => pad2(h12), g: () => h12, i: () => pad2(p.i), s: () => pad2(p.s),
			a: () => (p.H < 12 ? 'am' : 'pm'), A: () => (p.H < 12 ? 'AM' : 'PM'),
		};
		let out = '';
		for (let k = 0; k < fmt.length; k++) {
			const ch = fmt[k];
			if (ch === '\\') { out += fmt[++k] || ''; continue; }
			out += map[ch] ? map[ch]() : ch;
		}
		return out;
	}
	const fmtDate = (v) => (v ? phpDate(DATE_FMT, dateParts(v)) : '—');
	/** Wall-clock time as entered (datetime-local), without timezone conversion. */
	const fmtDateTime = (v) => { if (!v) return '—'; const p = dateParts(v); return phpDate(DATE_FMT, p) + ' ' + phpDate(TIME_FMT, p); };

	/* ---------------- hooks ---------------- */

	function useRoute() {
		const read = () => {
			const parts = (window.location.hash || '#/dashboard').replace(/^#\/?/, '').split('/');
			return { name: parts[0] || 'dashboard', id: parts[1] ? parseInt(parts[1], 10) : null, sub: parts[2] || null };
		};
		const [route, setRoute] = useState(read);
		useEffect(() => {
			const f = () => setRoute(read());
			window.addEventListener('hashchange', f);
			return () => window.removeEventListener('hashchange', f);
		}, []);
		return route;
	}

	function useLoad(fn, deps) {
		const [s, setS] = useState({ loading: true, data: null, error: null });
		const ref = useRef(fn);
		ref.current = fn;
		const reload = useCallback(() => {
			setS((x) => Object.assign({}, x, { loading: true }));
			return ref.current().then((data) => setS({ loading: false, data, error: null }), (error) => setS({ loading: false, data: null, error }));
		}, []);
		useEffect(() => { reload(); }, deps);
		const set = useCallback((data) => setS({ loading: false, data, error: null }), []);
		return [s, reload, set];
	}

	function useForm(init) {
		const [f, setF] = useState(init);
		const bind = (k) => ({ value: f[k] == null ? '' : f[k], onChange: (e) => setF(Object.assign({}, f, { [k]: e.target.value })) });
		return [f, bind, setF];
	}

	/* ---------------- primitives ---------------- */

	/** In the demo, pdfs of the training plan, season planning, exercises and trainings are off: a disabled button says so. */
	const demoPdf = (label, size) => h(Btn, { size, disabled: true }, label);

	function Btn(props) {
		const { kind = 'secondary', size, children, ...rest } = props;
		return h('button', Object.assign({ type: 'button', className: cx('obc-btn', 'obc-btn--' + kind, size && 'obc-btn--' + size) }, rest), children);
	}

	/** DELETE after a confirm. Resolves with the response; rejects with null when cancelled. */
	const destroy = (url, question) => (window.confirm(question) ? api(url, { method: 'DELETE' }) : Promise.reject(null));
	const Badge = ({ tone, children, title }) => h('span', { className: 'obc-badge obc-badge--' + (tone || 'neutral'), title }, children);
	const StateBadge = ({ state, labels }) => h(Badge, { tone: TONE[state] }, (labels || L.state)[state] || state);
	const Field = ({ label, children, wide, hint }) => h('label', { className: cx('obc-field', wide && 'obc-field--wide') }, h('span', { className: 'obc-field__label' }, label), children, hint && h('span', { className: 'obc-muted obc-small' }, hint));
	const Loading = () => h('div', { className: 'obc-loading', role: 'status' }, __('Laden…', 'online-basketball-coach'));
	const Empty = ({ children }) => h('div', { className: 'obc-empty' }, children);

	/** Empty list with a heading, an explanation and an optional next step (link or button). */
	const EmptyState = ({ title, text, href, action, onAction }) => h('div', { className: 'obc-empty obc-empty--act' },
		title && h('strong', { className: 'obc-empty__title' }, title),
		text && h('p', null, text),
		action && (href ? h('a', { href, className: 'obc-more' }, action, h('span', { 'aria-hidden': true }, ' ›')) : h('button', { type: 'button', className: 'obc-more', onClick: onAction }, action, h('span', { 'aria-hidden': true }, ' ›'))));
	/** A search or filter without results: its own message, with "Filters wissen". */
	const NoResult = ({ text, onClear }) => h(EmptyState, { title: __('Geen resultaat', 'online-basketball-coach'), text: text || __('Niets gevonden met deze zoekterm of filters.', 'online-basketball-coach'), action: onClear && __('Filters wissen', 'online-basketball-coach'), onAction: onClear });

	function Alert({ tone = 'error', children, onClose }) {
		return h('div', { className: 'obc-alert obc-alert--' + tone, role: tone === 'error' ? 'alert' : 'status' },
			h('div', { className: 'obc-alert__body' }, children),
			onClose && h('button', { type: 'button', className: 'obc-alert__close', onClick: onClose, 'aria-label': __('Sluiten', 'online-basketball-coach') }, '×'));
	}

	function ErrorNote({ error, onClose }) {
		if (!error) return null;
		return h(Alert, { tone: 'error', onClose },
			h('span', null, error.message || __('Er ging iets mis.', 'online-basketball-coach')),
			error.details && error.details.conflicts && h('ul', { className: 'obc-alert__list' }, error.details.conflicts.map((c, n) => h('li', { key: n }, c.message))),
			error.request_id && h('code', { className: 'obc-reqid' }, error.request_id));
	}

	/** Back link: to the screen you came from, otherwise to the fixed parent (back = [href, label]). */
	function BackLink({ back }) {
		const o = navOrigin();
		if (o) return h('a', { className: 'obc-back', href: o.h, onClick: (e) => { e.preventDefault(); navBack(o); } }, '← ' + (o.h === back[0] ? back[1] : o.label));
		return h('a', { className: 'obc-back', href: back[0] }, '← ' + back[1]);
	}

	function Page({ eyebrow, title, actions, back, children }) {
		useEffect(() => { navTitle(title); });
		return h('div', { className: 'obc-page' },
			h('header', { className: 'obc-page__head' },
				h('div', null,
					back && h(BackLink, { back }),
					eyebrow && h('p', { className: 'obc-eyebrow' }, eyebrow),
					h('h1', { className: 'obc-title' }, title)),
				actions && h('div', { className: 'obc-page__actions' }, actions)),
			children);
	}

	function Card({ title, aside, children, pad = true }) {
		return h('section', { className: 'obc-card' },
			title && h('header', { className: 'obc-card__head' }, h('h2', { className: 'obc-card__title' }, title), aside),
			h('div', { className: pad ? 'obc-card__body' : '' }, children));
	}

	function Table({ columns, rows, rowKey, empty, sort, onSort, rowClass }) {
		if (!rows.length) return h(Empty, null, empty || __('Geen resultaten.', 'online-basketball-coach'));
		const head = (c) => {
			if (!c.sort || !onSort) return c.label;
			const on = sort && sort.key === c.key;
			return h('button', { type: 'button', className: cx('obc-sort', on && 'is-on'), onClick: () => onSort(c.key), title: __('Sorteren', 'online-basketball-coach') },
				c.label, h('span', { className: 'obc-sort__icon', 'aria-hidden': 'true' }, on ? (sort.dir === 'desc' ? '▼' : '▲') : '↕'));
		};
		return h('div', { className: 'obc-tablewrap' },
			h('table', { className: 'obc-table' },
				h('thead', null, h('tr', null, columns.map((c) => h('th', { key: c.key, scope: 'col', className: c.num ? 'is-num' : '', 'aria-sort': c.sort && sort && sort.key === c.key ? (sort.dir === 'desc' ? 'descending' : 'ascending') : undefined }, head(c))))),
				h('tbody', null, rows.map((r) => h('tr', { key: rowKey(r), className: rowClass ? rowClass(r) || undefined : undefined }, columns.map((c) => h('td', { key: c.key, className: c.num ? 'is-num' : '' }, c.render ? c.render(r) : r[c.key])))))));
	}

	const INFIX = /^((van|de|der|den|het|ten|ter|te|in|'t|op|aan|bij|uit|von|du|da|di|le|la|el|al)\s+)+/i;
	/** Sort key for "achternaam, voornaam" without tussenvoegsel, as Dutch member lists do. */
	const nameKey = (r) => (r.last_name != null ? r.last_name.replace(INFIX, '') + ' ' + (r.first_name || '') : r.name || '');
	const collator = new Intl.Collator(LOCALE, { numeric: true, sensitivity: 'base' });
	/** Option lists: people on last name without tussenvoegsel, everything else on name (numeric aware). */
	const personKey = (p) => { if (p.last_name != null) return nameKey(p); const w = String(p.name || '').trim().split(/\s+/); return w.length > 1 ? w.slice(1).join(' ').replace(INFIX, '') + ' ' + w[0] : w[0] || ''; };
	const byName = (list, k) => (list || []).slice().sort((a, b) => collator.compare(String(a[k || 'name'] || ''), String(b[k || 'name'] || '')));
	const cmpVal = (a, b) => (typeof a === 'number' && typeof b === 'number' ? a - b : collator.compare(String(a), String(b)));

	/** Table with clickable column headers (columns with a sort(row) function) and client-side paging. */

	function Pager({ page, perPage, total, onPage }) {
		const pages = Math.max(1, Math.ceil(total / perPage));
		if (pages <= 1) return null;
		return h('nav', { className: 'obc-pager', 'aria-label': __('Paginering', 'online-basketball-coach') },
			h(Btn, { size: 'sm', disabled: page <= 1, onClick: () => onPage(page - 1) }, __('Vorige', 'online-basketball-coach')),
			h('span', { className: 'obc-mono' }, page + ' / ' + pages),
			h(Btn, { size: 'sm', disabled: page >= pages, onClick: () => onPage(page + 1) }, __('Volgende', 'online-basketball-coach')));
	}


	function FormGrid({ onSubmit, onCancel, submitLabel, busy, error, children }) {
		return h('form', { className: 'obc-form', onSubmit: (e) => { e.preventDefault(); onSubmit(); } },
			h(ErrorNote, { error }),
			h('div', { className: 'obc-form__grid' }, children),
			h('div', { className: 'obc-form__actions' },
				h(Btn, { kind: 'primary', type: 'submit', disabled: busy }, submitLabel || __('Opslaan', 'online-basketball-coach')),
				onCancel && h(Btn, { kind: 'ghost', onClick: onCancel }, __('Annuleren', 'online-basketball-coach'))));
	}

	function useSubmit(fn, onDone) {
		const [busy, setBusy] = useState(false);
		const [error, setError] = useState(null);
		const submit = () => {
			setBusy(true); setError(null);
			return fn().then((r) => { setBusy(false); onDone && onDone(r); }, (e) => { setBusy(false); setError(e); });
		};
		return [submit, busy, error];
	}

	const plural = (n, one, many) => sprintf(n === 1 ? one : many, n);
	const docReq = (ctx, path, method, data) => (typeof FormData !== 'undefined' && data instanceof FormData ? wp.apiFetch({ path: CFG.base + ctx.base + path, method, body: data }) : api(ctx.base + path, { method, data }));
	function Tabs({ tabs, value, onChange }) {
		return h('div', { className: 'obc-tabs', role: 'tablist' }, tabs.map(([k, label]) => h('button', { key: k, type: 'button', role: 'tab', 'aria-selected': value === k, className: cx('obc-tab', value === k && 'is-active'), onClick: () => onChange(k) }, label)));
	}

	function Check({ label, checked, onChange, disabled }) {
		return h('label', { className: 'obc-check' }, h('input', { type: 'checkbox', checked: !!checked, disabled, onChange: (e) => onChange(e.target.checked) }), h('span', null, label));
	}

	/* ---------------- import: skills from Excel/csv ---------------- */

	const IMPORT_FIELDS = {
		skills: [
			['title', __('Naam', 'online-basketball-coach'), ['naam', 'vaardigheid', 'titel', 'name', 'onderwerp', 'skill']],
			['type', __('Vaardigheidscategorie', 'online-basketball-coach'), ['categorie', 'soort', 'type', 'vaardigheidscategorie', 'thema', 'domein']],
			['tags', __('Tags', 'online-basketball-coach'), ['tags', 'tag', 'labels', 'trefwoorden']],
			['description', __('Beschrijving', 'online-basketball-coach'), ['beschrijving', 'omschrijving', 'toelichting', 'description', 'uitleg']],
			['points', __('Leerpunten', 'online-basketball-coach'), ['leerpunten', 'leerpunt', 'aandachtspunten', 'coachpunten', 'coachingpunten', 'points']],
			['video_url', __('Video’s (https)', 'online-basketball-coach'), ['video', 'videos', 'videolink', 'videolinks', 'link', 'links', 'url', 'youtube']],
			['start', __('Leeftijdscategorie (begint in)', 'online-basketball-coach'), ['leeftijdscategorie', 'leeftijd', 'begintin', 'start', 'leeftijdsgroep']],
			['repeat', __('Herhalen in', 'online-basketball-coach'), ['herhalen', 'herhalenin', 'herhaling', 'herhalingen', 'herhaal']],
		],
	};
	const IMPORT_ACTION = { create: [__('Nieuw', 'online-basketball-coach'), 'ok'], update: [__('Bijwerken', 'online-basketball-coach'), 'info'], unchanged: [__('Ongewijzigd', 'online-basketball-coach'), 'neutral'], skip: [__('Overgeslagen', 'online-basketball-coach'), 'neutral'], error: [__('Fout', 'online-basketball-coach'), 'error'] };
	const IMPORT_FIELD_LABEL = {}; IMPORT_FIELDS.skills.forEach(([k, l]) => { IMPORT_FIELD_LABEL[k] = l; });
	IMPORT_FIELD_LABEL.type_id = __('Vaardigheidscategorie', 'online-basketball-coach');
	const normHead = (s) => String(s || '').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/[^a-z0-9]/g, '');

	function decodeFile(buf) {
		try { return new TextDecoder('utf-8', { fatal: true }).decode(buf).replace(/^﻿/, ''); } catch (e) { return new TextDecoder('windows-1252').decode(buf); }
	}

	function parseCsv(text) {
		let lines = text.replace(/\r\n?/g, '\n');
		let delim = null;
		const sep = /^sep=(.)\n/i.exec(lines);
		if (sep) { delim = sep[1]; lines = lines.slice(sep[0].length); }
		if (!delim) {
			const first = lines.split('\n').find((l) => l.trim()) || '';
			const count = (c) => first.split(c).length - 1;
			delim = [';', ',', '\t', '|'].sort((a, b) => count(b) - count(a))[0];
		}
		const rows = []; let row = []; let cell = ''; let q = false; let line = 1; let start = 1;
		for (let i = 0; i < lines.length; i++) {
			const ch = lines[i];
			if (q) {
				if (ch === '"') { if (lines[i + 1] === '"') { cell += '"'; i++; } else q = false; } else { if (ch === '\n') line++; cell += ch; }
			} else if (ch === '"' && cell === '') q = true;
			else if (ch === delim) { row.push(cell); cell = ''; }
			else if (ch === '\n') { row.push(cell); rows.push({ cells: row, line: start }); row = []; cell = ''; line++; start = line; }
			else cell += ch;
		}
		if (cell !== '' || row.length) { row.push(cell); rows.push({ cells: row, line: start }); }
		const filled = rows.filter((r) => r.cells.some((c) => c.trim() !== ''));
		if (!filled.length) return { delim, headers: [], rows: [] };
		const headers = filled[0].cells.map((hd, n) => hd.trim() || sprintf(__('Kolom %d', 'online-basketball-coach'), n + 1));
		return { delim, headers, rows: filled.slice(1).map((r) => ({ line: r.line, cells: r.cells.map((c) => c.trim()) })) };
	}

	function guessMapping(headers) {
		const norm = headers.map(normHead);
		const used = new Set(); const map = {};
		IMPORT_FIELDS.skills.forEach(([key, , syn]) => {
			let i = norm.findIndex((x, n) => !used.has(n) && syn.includes(x));
			if (i < 0) i = norm.findIndex((x, n) => !used.has(n) && syn.some((y) => y.length >= 6 && x.indexOf(y) === 0));
			if (i >= 0) { map[key] = i; used.add(i); }
		});
		return map;
	}

	/** Skills from a csv file (Excel: Opslaan als, CSV): map the columns, check, then import; optionally placed in a draft plan. */
	function Importer({ ctx, onDone: afterImport, initialFile }) {
		const [file, setFile] = useState(null);
		const [map, setMap] = useState({});
		const [opt, setOpt] = useState({ update_existing: true, plan_id: null });
		const [result, setResult] = useState(null);
		const [done, setDone] = useState(null);
		const [busy, setBusy] = useState(false);
		const [err, setErr] = useState(null);
		const [filter, setFilter] = useState('');
		const [pls] = useLoad(() => api(ctx.base + '/plan'), [ctx.clubId]);
		const drafts = pls.data ? pls.data.versions.filter((v) => v.status === 'draft') : [];
		const planId = opt.plan_id != null ? opt.plan_id : (drafts[0] ? String(drafts[0].id) : '');
		const inputRef = useRef(null);
		const reset = () => { setFile(null); setMap({}); setResult(null); setDone(null); setErr(null); setFilter(''); if (inputRef.current) inputRef.current.value = ''; };
		const load = (f) => {
			if (!f) return;
			setErr(null); setResult(null); setDone(null);
			const rd = new FileReader();
			rd.onload = () => {
				const p = parseCsv(decodeFile(rd.result));
				if (!p.headers.length || !p.rows.length) { setErr({ message: __('Geen rijen gevonden. Is dit een CSV-bestand met een kopregel?', 'online-basketball-coach') }); return; }
				setFile(Object.assign({ name: f.name }, p));
				setMap(guessMapping(p.headers));
			};
			rd.readAsArrayBuffer(f);
		};
		useEffect(() => { if (initialFile) load(initialFile); }, [initialFile]);
		const setO = (k, v) => { setResult(null); setOpt(Object.assign({}, opt, { [k]: v })); };
		const rows = () => file.rows.map((r) => { const o = { _line: r.line }; Object.keys(map).forEach((k) => { if (map[k] != null && map[k] !== '') o[k] = r.cells[map[k]] || ''; }); return o; });
		const run = (dry) => {
			setBusy(true); setErr(null);
			const all = rows(); const chunks = [];
			for (let i = 0; i < all.length; i += 500) chunks.push(all.slice(i, i + 500));
			const merged = { summary: { create: 0, update: 0, unchanged: 0, skip: 0, error: 0 }, rows: [], notes: [] };
			chunks.reduce((p, c) => p.then(() => api(ctx.base + '/import/skills', { method: 'POST', data: { rows: c, dry_run: dry, update_existing: opt.update_existing, plan_id: planId || undefined } }).then((r) => {
				Object.keys(merged.summary).forEach((k) => { merged.summary[k] += r.summary[k] || 0; });
				merged.rows = merged.rows.concat(r.rows);
				(r.notes || []).forEach((n) => { if (merged.notes.indexOf(n) < 0) merged.notes.push(n); });
			})), Promise.resolve()).then(() => {
				setBusy(false);
				if (dry) setResult(merged); else { setDone(merged); setResult(null); if (afterImport) afterImport(merged); }
			}, (e) => { setBusy(false); setErr(e); });
		};
		const s = result && result.summary;
		const shown = result ? result.rows.filter((r) => !filter || r.action === filter) : [];
		return h('div', { className: 'obc-stack' },
			h(ErrorNote, { error: err, onClose: () => setErr(null) }),
			done && h(Alert, { tone: done.summary.error ? 'warn' : 'ok', onClose: reset },
				h('strong', null, __('Import voltooid.', 'online-basketball-coach')), ' ',
				sprintf(__('%1$d nieuw, %2$d bijgewerkt, %3$d ongewijzigd, %4$d overgeslagen, %5$d fouten.', 'online-basketball-coach'), done.summary.create, done.summary.update, done.summary.unchanged, done.summary.skip, done.summary.error)),
			h(Card, { title: __('Bestand', 'online-basketball-coach') },
				h('p', { className: 'obc-muted obc-small' }, __('Eén regel per vaardigheid. Uit Excel: Opslaan als, CSV (puntkomma gescheiden). Bestaande vaardigheden worden herkend op naam; een onbekende vaardigheidscategorie wordt aangemaakt. Met een concept koppel je meteen de leeftijdscategorie waar de vaardigheid begint en waar ze herhaald wordt.', 'online-basketball-coach')),
				h('div', { className: 'obc-inline' },
					h('input', { ref: inputRef, type: 'file', accept: '.csv,.txt,text/csv', onChange: (e) => load(e.target.files[0]), 'aria-label': __('CSV-bestand', 'online-basketball-coach') }),
					file && h('span', { className: 'obc-muted obc-small' }, sprintf(__('%1$s · %2$d rijen · scheidingsteken %3$s', 'online-basketball-coach'), file.name, file.rows.length, file.delim === '\t' ? 'tab' : file.delim)))),
			file && !done && h(Card, { title: __('Kolommen koppelen', 'online-basketball-coach') },
				h('div', { className: 'obc-form__grid' },
					IMPORT_FIELDS.skills.map(([k, label]) => h(Field, { key: k, label },
						h('select', { className: 'obc-input', value: map[k] == null ? '' : map[k], onChange: (e) => { const v = e.target.value; setResult(null); setMap(Object.assign({}, map, { [k]: v === '' ? null : parseInt(v, 10) })); } },
							h('option', { value: '' }, __('— niet gebruiken —', 'online-basketball-coach')),
							file.headers.map((hd, n) => h('option', { key: n, value: n }, hd))),
						h('span', { className: 'obc-muted obc-small obc-import__ex' }, map[k] != null && file.rows[0] ? (file.rows[0].cells[map[k]] || '—') : ' ')))),
				map.title == null && h('p', { className: 'obc-small', style: { color: 'var(--obc-warn)' } }, __('Koppel de kolom met de naam van de vaardigheid.', 'online-basketball-coach')),
				h('div', { className: 'obc-form__grid', style: { marginTop: 16 } },
					h(Field, { label: __('Koppelen in concept', 'online-basketball-coach') }, h('select', { className: 'obc-input', value: planId, onChange: (e) => setO('plan_id', e.target.value) },
						h('option', { value: '' }, __('Niet koppelen, alleen de bibliotheek', 'online-basketball-coach')), drafts.map((v) => h('option', { key: v.id, value: v.id }, v.title))),
						h('span', { className: 'obc-muted obc-small' }, drafts.length ? __('Gebruikt de kolommen Leeftijdscategorie en Herhalen in. Er gaat niets uit het plan.', 'online-basketball-coach') : __('Er is geen concept. Maak eerst een nieuwe versie van het plan om leeftijdscategorieën te koppelen.', 'online-basketball-coach')))),
				h('div', { className: 'obc-checks', style: { marginTop: 12 } },
					h(Check, { label: __('Bestaande vaardigheden bijwerken (lege cellen overschrijven niets)', 'online-basketball-coach'), checked: opt.update_existing, onChange: (v) => setO('update_existing', v) })),
				h('div', { className: 'obc-form__actions', style: { marginTop: 16 } },
					h(Btn, { kind: 'primary', disabled: map.title == null || busy, onClick: () => run(true) }, busy && !result ? __('Controleren…', 'online-basketball-coach') : __('Controleren', 'online-basketball-coach')),
					h(Btn, { kind: 'ghost', onClick: reset }, __('Ander bestand', 'online-basketball-coach')))),
			result && h(Card, { title: __('Controle', 'online-basketball-coach'), aside: h('span', { className: 'obc-muted obc-small' }, __('Er is nog niets opgeslagen.', 'online-basketball-coach')) },
				h('div', { className: 'obc-kpis' },
					['create', 'update', 'unchanged', 'skip', 'error'].filter((k) => k !== 'skip' || s.skip).map((k) => h('button', { key: k, type: 'button', className: cx('obc-kpi', filter === k && 'is-active'), onClick: () => setFilter(filter === k ? '' : k) },
						h('span', { className: 'obc-kpi__value' }, s[k]), h('span', { className: 'obc-kpi__label' }, IMPORT_ACTION[k][0])))),
				result.notes.map((n, i) => h(Alert, { key: i, tone: 'error' }, n)),
				h(Table, {
					rowKey: (r) => r.line, rows: shown.slice(0, 300), empty: __('Geen regels in deze selectie.', 'online-basketball-coach'),
					columns: [
						{ key: 'line', label: __('Regel', 'online-basketball-coach'), render: (r) => h('span', { className: 'obc-mono' }, r.line) },
						{ key: 'name', label: __('Naam', 'online-basketball-coach'), render: (r) => r.name || '—' },
						{ key: 'action', label: __('Actie', 'online-basketball-coach'), render: (r) => h(Badge, { tone: IMPORT_ACTION[r.action][1] }, IMPORT_ACTION[r.action][0]) },
						{ key: 'detail', label: __('Details', 'online-basketball-coach'), render: (r) => h('span', { className: 'obc-small' },
							r.message && h('span', { style: { color: 'var(--obc-err)' } }, r.message),
							r.changes && r.changes.length ? h('span', { className: 'obc-muted' }, sprintf(__('Wijzigt: %s', 'online-basketball-coach'), r.changes.map((c) => IMPORT_FIELD_LABEL[c] || c).join(', '))) : null,
							r.links && r.links.length ? h('span', null, r.links.join(' · ')) : null,
							(r.warnings || []).map((w, i) => h('span', { key: i, style: { display: 'block', color: 'var(--obc-warn)' } }, w))) },
					],
				}),
				shown.length > 300 && h('p', { className: 'obc-muted obc-small' }, sprintf(__('Eerste 300 van %d regels getoond.', 'online-basketball-coach'), shown.length)),
				h('div', { className: 'obc-form__actions', style: { marginTop: 16 } },
					h(Btn, { kind: 'primary', disabled: busy || !(s.create + s.update), onClick: () => run(false) }, busy ? __('Importeren…', 'online-basketball-coach') : sprintf(__('Importeren (%1$d nieuw, %2$d bijwerken)', 'online-basketball-coach'), s.create, s.update)),
					s.error > 0 && h('span', { className: 'obc-muted obc-small' }, __('Regels met een fout worden overgeslagen.', 'online-basketball-coach')))));
	}

	/* ---------------- technical training plan ---------------- */

	const PLAN_STATE = { draft: __('Concept', 'online-basketball-coach'), adopted: __('Vastgesteld', 'online-basketball-coach'), archived: __('Gearchiveerd', 'online-basketball-coach') };

	/** Opleidingsplan: with the leerlijn, its learning goals per age come first; the plan document (vision, chapters) next to it. */
	function Plan({ ctx }) {
		const [tab, setTab] = useState('leerlijn');
		if (!CFG.leerlijn) return h(PlanDoc, { ctx });
		const tabs = h(Tabs, { tabs: [['leerlijn', __('Leerlijn per leeftijd', 'online-basketball-coach')], ['plan', __('Plan en visie', 'online-basketball-coach')]], value: tab, onChange: setTab });
		return tab === 'leerlijn' ? h(LrnPlan, { ctx, top: tabs }) : h(PlanDoc, { ctx, top: tabs });
	}

	/** Goals × ages of the published leerlijn, grouped by theme; principles in coach language below. */
	function LrnAges({ L }) {
		const [closed, setClosed] = useBackState('lrn_ages_closed', []);
		const [hl, setHl] = useState(null);
		const cols = LRN_AGES.concat(['U22']);
		const ph = (ages, c) => ages[LRN_AGES.indexOf(c) >= 0 ? c : 'U20'];
		// A phase opens the goal at that age with only the skills in that phase (U22 follows U20, with a note there).
		const open = (g, c, p) => {
			const age = LRN_AGES.indexOf(c) >= 0 ? c : 'U20';
			try { window.sessionStorage.setItem('obc_lrn_pick', JSON.stringify({ goal: g.code, age, ph: p, u22: c === 'U22' })); } catch (e) { /* storage off */ }
			go(lrnHash(age, g.code));
		};
		const toggle = (c) => setClosed(closed.indexOf(c) >= 0 ? closed.filter((x) => x !== c) : closed.concat([c]));
		const goalsOf = (t) => L.goals.filter((g) => g.theme === t.code);
		const themes = L.themes.filter((t) => goalsOf(t).length);
		const count = (c) => c === 'U22' ? __('volgt U20', 'online-basketball-coach') : plural(L.goals.filter((g) => g.ages[c]).length, __('%d doel', 'online-basketball-coach'), __('%d doelen', 'online-basketball-coach'));
		const phBtn = (g, c, i) => {
			const p = ph(g.ages, c);
			if (!p) return h('span', { className: 'obc-op__none' }, h('span', { 'aria-hidden': true }, '—'), h('span', { className: 'obc-vh' }, sprintf(__('%1$s, %2$s: geldt nog niet', 'online-basketball-coach'), c, g.name)));
			// A goal whose skills are in more phases at this age shows them side by side (A/V); it then opens with all skills.
			const age = LRN_AGES.indexOf(c) >= 0 ? c : 'U20';
			const ps = lrnPhases(L, g.code, age);
			if (ps.length > 1) {
				const say = lrnPhSay(ps);
				return h('button', { type: 'button', className: 'obc-op__ph obc-op__ph--mix obc-op__ph--n' + ps.length, 'aria-label': c + ', ' + g.name + ', ' + say, title: c + ': ' + sprintf(__('vaardigheden in de fasen %s', 'online-basketball-coach'), say), onClick: () => open(g, c, null), onFocus: () => setHl({ g: g.code, c: i }), onBlur: () => setHl(null) }, ps.map((q) => h('i', { key: q, className: 'obc-op__ph--' + q }, q)));
			}
			return h('button', { type: 'button', className: 'obc-op__ph obc-op__ph--' + p, 'aria-label': c + ', ' + g.name + ', ' + LRN_PH[p], title: c + ': ' + LRN_PH[p] + ' · ' + LRN_PHD[p], onClick: () => open(g, c, p), onFocus: () => setHl({ g: g.code, c: i }), onBlur: () => setHl(null) }, p);
		};
		// Principles table (below): phase per age, not clickable.
		const cell = (p, i) => h('td', { key: i, className: cx('obc-lrnplan__c', i > 5 && 'is-follow') }, p ? h('span', { title: LRN_PH[p] }, lrnDot(p, 26)) : h('span', { className: 'obc-lrnplan__none', 'aria-label': __('geen trainingsdoel', 'online-basketball-coach') }, '·'));
		const table = h('table', { className: 'obc-op', onMouseLeave: () => setHl(null) },
			h('colgroup', null, h('col', { className: 'obc-op__goalcol' }), cols.map((c) => h('col', { key: c }))),
			h('thead', null, h('tr', null, h('th', { scope: 'col' }, __('Leerdoel', 'online-basketball-coach')),
				cols.map((c, i) => h('th', { key: c, scope: 'col', className: cx('obc-op__c', i > 5 && 'is-follow', hl && hl.c === i && 'is-hl') }, c, h('span', null, count(c)))))),
			themes.map((t) => {
				const on = closed.indexOf(t.code) < 0;
				return h('tbody', { key: t.code },
					h('tr', { className: 'obc-op__theme' }, h('th', { scope: 'rowgroup', colSpan: cols.length + 1 },
						h('button', { type: 'button', 'aria-expanded': on, onClick: () => toggle(t.code) }, h('span', null, t.name), gcChevron(on)))),
					on && goalsOf(t).map((g) => h('tr', { key: g.code, className: cx('obc-op__row', hl && hl.g === g.code && 'is-hl') },
						h('th', { scope: 'row', className: 'obc-op__goal' }, g.name),
						cols.map((c, i) => h('td', { key: c, className: cx('obc-op__c', i > 5 && 'is-follow', hl && hl.c === i && 'is-hl'), onMouseEnter: () => setHl({ g: g.code, c: i }) }, phBtn(g, c, i))))));
			}));
		// Phone: a card per theme, per goal the ages with their phase.
		const cards = h('div', { className: 'obc-op__cards' }, themes.map((t) => {
			const on = closed.indexOf(t.code) < 0;
			return h('section', { key: t.code, className: 'obc-op__card' },
				h('h3', { className: 'obc-lrf__tname' }, h('button', { type: 'button', 'aria-expanded': on, onClick: () => toggle(t.code) }, h('span', null, t.name), h('span', { className: 'obc-lrf__chev', 'aria-hidden': true }, gcChevron(on)))),
				on && h('div', { className: 'obc-op__cardbody' }, goalsOf(t).map((g) => h('div', { key: g.code, className: 'obc-op__cgoal' },
					h('h4', null, g.name),
					h('div', { className: 'obc-op__pairs' }, cols.map((c, i) => h('div', { key: c, className: cx('obc-op__pair', i > 5 && 'is-follow') }, h('span', { className: 'obc-op__age' }, c), phBtn(g, c, i))))))));
		}));
		return h('div', { className: 'obc-stack obc-op-page' },
			h('p', { className: 'obc-lrv__hint' }, __('Kies een fase voor oefeningen. Twee of drie kleuren naast elkaar (zoals A/V): bij die leeftijd zitten de vaardigheden van het leerdoel in verschillende fasen, bijvoorbeeld een nieuwe vaardigheid aanleren naast een bekende verbeteren. Een streepje betekent dat dit leerdoel voor die leeftijd nog niet geldt.', 'online-basketball-coach')),
			h('div', { className: 'obc-op__legend' }, ['A', 'T', 'V'].map((p) => h('div', { key: p, className: 'obc-op__leg' },
				h('span', { className: 'obc-op__ph obc-op__ph--' + p, 'aria-hidden': true }, p),
				h('span', null, h('strong', null, LRN_PH[p]), h('span', { className: 'obc-op__legd' }, LRN_PHD[p]))))),
			h('div', { className: 'obc-op__wrap' }, table),
			cards,
			h('p', { className: 'obc-muted obc-small', style: { margin: 0 } }, __('U22 volgt U20. Beide kolommen tonen dezelfde fasen.', 'online-basketball-coach')),
			h(Card, { title: __('Spelprincipes in coachtaal', 'online-basketball-coach'), pad: false }, h('div', { style: { overflowX: 'auto' } }, h('table', { className: 'obc-lrnplan' },
				h('thead', null, h('tr', null, h('th', { scope: 'col' }, __('Spelprincipe', 'online-basketball-coach')), cols.map((c, i) => h('th', { key: c, scope: 'col', className: cx('obc-lrnplan__c', i > 5 && 'is-follow') }, c)))),
				Array.from(new Set(L.principles.map((p) => p.moment))).map((m) => h('tbody', { key: m },
					h('tr', null, h('th', { scope: 'rowgroup', colSpan: cols.length + 1, className: 'obc-lrnplan__theme' }, m)),
					L.principles.filter((p) => p.moment === m).map((p) => h('tr', { key: p.id }, h('td', { className: 'obc-lrnplan__goal' }, h('strong', null, p.coach), h('span', { className: 'obc-muted obc-small', style: { display: 'block' } }, [p.name, p.en].filter(Boolean).join(' · '))), cols.map((c, i) => cell(ph(p.ages, c), i, null, ''))))))))),
			L.cross.length > 0 && h(Card, { title: __('Overkoepelend', 'online-basketball-coach') }, h('ul', { style: { margin: 0, paddingLeft: '18px' } }, L.cross.map((c) => h('li', { key: c.name }, h('strong', null, c.name), ' · ', c.text)))));
	}

	/** Goals × ages of the published leerlijn, grouped by theme; principles in coach language below. */
	function LrnPlan({ ctx, top }) {
		const [s] = useLoad(() => api(ctx.base + '/leerlijn'), [ctx.clubId]);
		const page = (body) => h(Page, { title: __('Opleidingsplan', 'online-basketball-coach') }, top, body);
		if (s.error) return page(h(ErrorNote, { error: s.error }));
		if (!s.data) return page(h(Loading));
		const L = s.data;
		const cols = LRN_AGES.concat(['U22', 'SE']);
		const ph = (ages, c) => ages[LRN_AGES.indexOf(c) >= 0 ? c : 'U20'];
		const open = (g, c) => { go(lrnHash(LRN_AGES.indexOf(c) >= 0 ? c : 'U20', g.code)); };
		const cell = (p, i, onClick, title) => h('td', { key: i, className: cx('obc-lrnplan__c', i > 5 && 'is-follow') }, p ? (onClick ? h('button', { type: 'button', className: 'obc-lrnplan__btn', onClick, title }, lrnDot(p, 26)) : h('span', { title }, lrnDot(p, 26))) : h('span', { className: 'obc-lrnplan__none', 'aria-label': __('geen trainingsdoel', 'online-basketball-coach') }, '·'));
		const head = h('thead', null, h('tr', null, h('th', { scope: 'col' }, __('Leerdoel', 'online-basketball-coach')), cols.map((c, i) => h('th', { key: c, scope: 'col', className: cx('obc-lrnplan__c', i > 5 && 'is-follow') }, c, h('span', null, i > 5 ? __('volgt U20', 'online-basketball-coach') : plural(L.goals.filter((g) => g.ages[c]).length, __('%d doel', 'online-basketball-coach'), __('%d doelen', 'online-basketball-coach')))))));
		return page(h('div', { className: 'obc-stack' },
			h('p', { className: 'obc-hint', style: { margin: 0 } }, sprintf(__('%1$s: %2$d leerdoelen in %3$d thema\'s. Per leeftijd zie je of je een leerdoel aanleert, toepast of verbetert; een leeg vak betekent nog geen trainingsdoel. Klik op een fase voor de oefeningen.', 'online-basketball-coach'), L.version.label, L.goals.length, L.themes.length)),
			h('div', { className: 'obc-lrn__legend' }, ['A', 'T', 'V'].map((p) => h('span', { key: p, title: LRN_PHD[p] }, lrnDot(p), h('strong', null, LRN_PH[p]), ' · ', LRN_PHD[p]))),
			h(Card, { pad: false }, h('div', { style: { overflowX: 'auto' } }, h('table', { className: 'obc-lrnplan' }, head,
				L.themes.map((t) => h('tbody', { key: t.code },
					h('tr', null, h('th', { scope: 'rowgroup', colSpan: cols.length + 1, className: 'obc-lrnplan__theme' }, t.name)),
					L.goals.filter((g) => g.theme === t.code).map((g) => h('tr', { key: g.code }, h('td', { className: 'obc-lrnplan__goal' }, g.name), cols.map((c, i) => { const p = ph(g.ages, c); return cell(p, i, p ? () => open(g, c) : null, p ? c + ': ' + LRN_PH[p] : ''); })))))))),
			h(Card, { title: __('Spelprincipes in coachtaal', 'online-basketball-coach'), pad: false }, h('div', { style: { overflowX: 'auto' } }, h('table', { className: 'obc-lrnplan' },
				h('thead', null, h('tr', null, h('th', { scope: 'col' }, __('Spelprincipe', 'online-basketball-coach')), cols.map((c, i) => h('th', { key: c, scope: 'col', className: cx('obc-lrnplan__c', i > 5 && 'is-follow') }, c)))),
				Array.from(new Set(L.principles.map((p) => p.moment))).map((m) => h('tbody', { key: m },
					h('tr', null, h('th', { scope: 'rowgroup', colSpan: cols.length + 1, className: 'obc-lrnplan__theme' }, m)),
					L.principles.filter((p) => p.moment === m).map((p) => h('tr', { key: p.id }, h('td', { className: 'obc-lrnplan__goal' }, h('strong', null, p.coach), h('span', { className: 'obc-muted obc-small', style: { display: 'block' } }, p.name)), cols.map((c, i) => cell(ph(p.ages, c), i, null, ''))))))))),
			L.cross.length > 0 && h(Card, { title: __('Overkoepelend', 'online-basketball-coach') }, h('ul', { style: { margin: 0, paddingLeft: '18px' } }, L.cross.map((c) => h('li', { key: c.name }, h('strong', null, c.name), ' · ', c.text))))));
	}

	function PlanDoc({ ctx, top }) {
		const [s, reload] = useLoad(() => api(ctx.base + '/plan'), [ctx.clubId]);
		const [pick, setPick] = useState(null);
		const [importing, setImporting] = useState(false);
		const [view, setView] = useState('plan');
		const [filter, setFilter] = useState(null);
		const [err, setErr] = useState(null);
		const [notice, setNotice] = useState(null);
		const page = (body, actions) => h(Page, { title: __('Opleidingsplan', 'online-basketball-coach'), actions }, top, body);
		if (s.error) return page(h(ErrorNote, { error: s.error }));
		if (!s.data) return page(h(Loading));
		const d = s.data;
		const drafts = d.versions.filter((v) => v.status === 'draft');
		const id = pick || (d.current && d.current.id) || (drafts[0] && drafts[0].id) || null;
		const create = (from) => api(ctx.base + '/plan', { method: 'POST', data: from ? { from_id: from } : {} }).then((r) => { setPick(r.plan.id); reload(); }, setErr);
		const fromTemplate = (t) => {
			if (!window.confirm(sprintf(__('Een nieuw concept maken op basis van %1$s?\n\n%2$s\n\nVaardigheden die je al hebt, blijven zoals ze zijn. Daarna pas je alles aan en stel je het plan vast.', 'online-basketball-coach'), t.name, t.description))) return;
			setNotice(null);
			api(ctx.base + '/plan', { method: 'POST', data: { template: t.key } }).then((r) => { setPick(r.plan.id); setView('plan'); reload(); if (r.notice) setNotice(r.notice); }, setErr);
		};
		const actions = d.can_edit && h(Fragment, null,
			h(Btn, { size: 'sm', onClick: () => setImporting(true) }, __('Importeren uit Word', 'online-basketball-coach')),
			!drafts.length && (d.templates || []).map((t) => h(Btn, { key: t.key, size: 'sm', title: t.source || t.name, onClick: () => fromTemplate(t) }, sprintf(__('Concept uit %s', 'online-basketball-coach'), t.short || t.name))),
			!drafts.length && h(Btn, { size: 'sm', kind: 'primary', onClick: () => create(d.current ? d.current.id : null) }, d.current ? __('Nieuwe versie', 'online-basketball-coach') : __('Nieuw plan', 'online-basketball-coach')));
		if (importing) return page(h(PlanImportForm, { ctx, onCancel: () => setImporting(false), onDone: (r) => { setImporting(false); setPick(r.plan.id); reload(); } }));
		const list = d.can_edit || !id ? 'library' : 'skills';
		const tabList = [['plan', __('Plan', 'online-basketball-coach')], !d.can_edit && id && ['skills', __('Vaardigheden in het plan', 'online-basketball-coach')], (d.can_edit || d.can_skills) && ['library', __('Vaardighedenbibliotheek', 'online-basketball-coach')]].filter(Boolean);
		const tabs = tabList.length > 1 && h('div', { className: 'obc-tabs', role: 'tablist', style: { marginBottom: '12px' } }, tabList.map(([k, l]) => h('button', { key: k, type: 'button', role: 'tab', 'aria-selected': view === k, className: cx('obc-tab', view === k && 'is-active'), onClick: () => { setView(k); setFilter(null); if (k === 'plan') reload(); } }, l)));
		const onFilter = (fl) => { setFilter(Object.assign({ key: Date.now() }, fl)); setView(list); };
		if (view === 'library' && (d.can_edit || d.can_skills)) return page(h(Fragment, null, tabs, h(SkillLibraryView, { key: filter ? filter.key : 'lib', ctx, filter })));
		if (view === 'skills' && id) return page(h(Fragment, null, tabs, h(PlanSkillList, { key: id + '-' + (filter ? filter.key : 0), ctx, id, filter })));
		return page(h(Fragment, null,
			tabs,
			h(ErrorNote, { error: err, onClose: () => setErr(null) }),
			notice && h(Alert, { tone: 'ok', onClose: () => setNotice(null) }, notice),
			d.versions.length > 1 && h('div', { className: 'obc-inline', style: { marginBottom: '12px' } },
				h('select', { className: 'obc-input obc-input--sm', value: id || '', onChange: (e) => setPick(+e.target.value), 'aria-label': __('Versie', 'online-basketball-coach') },
					d.versions.map((v) => h('option', { key: v.id, value: v.id }, v.title + ' · ' + PLAN_STATE[v.status])))),
			id ? h(PlanView, { key: id, ctx, id, onChange: (r) => { if (r && r.deleted) { setPick(null); if (r.notice) setNotice(r.notice); } reload(); }, onFilter }) : h(Card, null, h(Empty, null, d.can_edit ? ((d.templates || []).length ? (CFG.nbb ? __('Nog geen opleidingsplan. Begin met het basisplan, een concept uit het Masterplan, een leeg plan of een eigen plan uit Word. Een concept pas je daarna aan aan je eigen manier van coachen.', 'online-basketball-coach') : __('Nog geen opleidingsplan. Begin met het basisplan, een leeg plan of een eigen plan uit Word. Het basisplan pas je daarna aan aan je eigen manier van coachen.', 'online-basketball-coach')) : __('Nog geen opleidingsplan. Begin met een nieuw plan of importeer een bestaand plan uit Word.', 'online-basketball-coach')) : __('Er is nog geen opleidingsplan.', 'online-basketball-coach')))), actions);
	}

	function PlanView({ ctx, id, onChange, onFilter }) {
		const [s, , set] = useLoad(() => api(ctx.base + '/plan/' + id), [id]);
		const [ch, setCh] = useState(0);
		const [err, setErr] = useState(null);
		const [note, setNote] = useState(null);
		if (s.error) return h(ErrorNote, { error: s.error });
		if (!s.data) return h(Loading);
		const p = s.data.plan, edit = p.perms.edit;
		const call = (path, method, data) => docReq(ctx, '/plan/' + id + path, method || 'POST', data).then((r) => { set(r); if (r.notice) setNote(r.notice); setErr(null); onChange && path.indexOf('/adopt') === 0 && onChange(); return r; }, (e) => { setErr(e); throw e; });
		const c = p.chapters[Math.min(ch, p.chapters.length - 1)];
		const moveCh = (i, dir) => call('/chapters/' + p.chapters[i].id, 'PATCH', { position: i + dir }).then(() => setCh(i + dir), () => {});
		return h(Fragment, null,
			h('div', { className: 'obc-page__head', style: { marginBottom: '10px' } },
				h('div', { style: { flex: '1 1 480px', minWidth: 0 } },
					h('div', { className: 'obc-muted obc-small' }, [p.season && sprintf(__('Seizoen %s', 'online-basketball-coach'), p.season.name), PLAN_STATE[p.status], p.adopted_at && sprintf(__('vastgesteld op %s', 'online-basketball-coach'), fmtDate(p.adopted_at.slice(0, 10))), p.decision && p.decision.ref].filter(Boolean).join(' · ')),
					edit ? h('input', { className: 'obc-input', defaultValue: p.title, onBlur: (e) => e.target.value !== p.title && call('', 'PATCH', { title: e.target.value }).catch(() => {}), 'aria-label': __('Titel', 'online-basketball-coach'), style: { fontWeight: 700, fontSize: '18px', marginTop: '4px', width: '100%' } }) : h('h2', { className: 'obc-card__title', style: { fontSize: '20px' } }, p.title)),
				h('div', { className: 'obc-actions' },
					p.pdf_url ? h('a', { className: 'obc-btn obc-btn--secondary obc-btn--sm', href: p.pdf_url, target: '_blank', rel: 'noopener' }, __('Pdf', 'online-basketball-coach')) : CFG.demo && demoPdf(__('Pdf', 'online-basketball-coach'), 'sm'),
					p.perms.adopt && h(Btn, { size: 'sm', kind: 'primary', onClick: () => window.confirm(__('Dit plan vaststellen? De vorige vastgestelde versie wordt gearchiveerd. Een vastgesteld plan wijzig je niet meer; voor het volgende seizoen maak je een nieuwe versie.', 'online-basketball-coach')) && call('/adopt').catch(() => {}) }, __('Vaststellen', 'online-basketball-coach')),
					edit && h(Btn, { size: 'sm', kind: 'danger', onClick: () => destroy(ctx.base + '/plan/' + id, __('Dit concept verwijderen?\n\nVaardigheden die een sjabloon (zoals het Masterplan) met dit concept in je bibliotheek heeft gezet, gaan ook weg, tenzij je ze hebt aangepast of gebruikt in een oefening, play of planning.', 'online-basketball-coach')).then((r) => onChange && onChange(r), (e) => e && setErr(e)) }, __('Concept verwijderen', 'online-basketball-coach')))),
			h(ErrorNote, { error: err, onClose: () => setErr(null) }),
			note && h(Alert, { tone: 'ok', onClose: () => setNote(null) }, note),
			h('div', { style: { display: 'grid', gridTemplateColumns: 'minmax(180px, 240px) minmax(0, 1fr)', gap: '16px', alignItems: 'start' } },
				h(Card, { title: __('Hoofdstukken', 'online-basketball-coach'), pad: false },
					h('ul', { className: 'obc-list obc-evlist' }, p.chapters.map((x, i) => h('li', { key: x.id, className: 'obc-list__row', style: { background: i === ch ? 'var(--obc-accent-soft)' : null } },
						h('button', { type: 'button', className: 'obc-linkbtn', style: { color: 'var(--obc-ink)', textAlign: 'left', fontWeight: i === ch ? 700 : 500 }, onClick: () => setCh(i) }, (i + 1) + '. ' + x.title),
						edit && h('span', { className: 'obc-inline' }, i > 0 && h(Btn, { size: 'sm', kind: 'ghost', 'aria-label': __('Omhoog', 'online-basketball-coach'), onClick: () => moveCh(i, -1) }, '↑'), i < p.chapters.length - 1 && h(Btn, { size: 'sm', kind: 'ghost', 'aria-label': __('Omlaag', 'online-basketball-coach'), onClick: () => moveCh(i, 1) }, '↓'))))),
					edit && h('div', { className: 'obc-card__body' }, h(Btn, { size: 'sm', onClick: () => { const t2 = window.prompt(__('Titel van het nieuwe hoofdstuk', 'online-basketball-coach')); if (t2) call('/chapters', 'POST', { title: t2 }).then((r) => setCh(r.plan.chapters.length - 1), () => {}); } }, __('+ Hoofdstuk', 'online-basketball-coach')))),
				c && (c.kind === 'skills'
					? h(SkillBoard, { ctx, plan: p, chapter: c, edit, call, onFilter })
					: h(PlanChapter, { key: c.id, chapter: c, edit, call, onRemove: () => window.confirm(sprintf(__('Hoofdstuk "%s" verwijderen?', 'online-basketball-coach'), c.title)) && call('/chapters/' + c.id, 'DELETE').then(() => setCh(0), () => {}) }))));
	}

	function PlanChapter({ chapter, edit, call, onRemove }) {
		const [title, setTitle] = useState(chapter.title);
		const [busy, setBusy] = useState(false);
		const rt = useRichText();
		useEffect(() => { if (edit) rt.init(chapter.body); }, [edit]);
		if (!edit) return h(Card, { title: chapter.title }, chapter.body ? h('div', { className: 'obc-wiki', style: { maxWidth: '70ch' }, dangerouslySetInnerHTML: { __html: chapter.body } }) : h('p', { className: 'obc-muted' }, __('Dit hoofdstuk is nog leeg.', 'online-basketball-coach')));
		const save = (e) => { e.preventDefault(); setBusy(true); call('/chapters/' + chapter.id, 'PATCH', { title: title.trim(), body: rt.html() }).then(() => setBusy(false), () => setBusy(false)); };
		return h(Card, { title: __('Hoofdstuk bewerken', 'online-basketball-coach'), aside: h(Btn, { size: 'sm', kind: 'danger', onClick: onRemove }, __('Verwijderen', 'online-basketball-coach')) },
			h('form', { onSubmit: save, style: { display: 'flex', flexDirection: 'column', gap: '12px' } },
				h(Field, { label: __('Titel', 'online-basketball-coach') }, h('input', { className: 'obc-input', required: true, maxLength: 160, value: title, onChange: (e) => setTitle(e.target.value) })),
				rt.toolbar(rt.baseTools.concat([rt.tableTool])),
				rt.tableBar,
				rt.box(__('Tekst van het hoofdstuk', 'online-basketball-coach')),
				h('div', { className: 'obc-actions' },
					h('button', { type: 'submit', className: 'obc-btn obc-btn--primary', disabled: busy }, busy ? __('Opslaan…', 'online-basketball-coach') : __('Opslaan', 'online-basketball-coach')))));
	}

	function SkillBoard({ ctx, plan, chapter, edit, call, onFilter }) {
		const [open, setOpen] = useState(null);
		const [mode, setMode] = useState('board');
		const [drag, setDrag] = useState(null);
		const [over, setOver] = useState(null);
		const cats = plan.categories.filter((c) => edit || plan.skills.some((s) => s.category_id === c.id));
		const sel = open && open.id ? plan.skills.find((s) => s.id === open.id) : null;
		const drop = (cid) => { setOver(null); if (!drag || drag.category_id === cid) return; call('/skills/' + drag.id, 'PATCH', { category_id: cid }).catch(() => {}); setDrag(null); };
		const card = (s) => h('div', { key: s.id, draggable: edit, onDragStart: () => setDrag(s), onDragEnd: () => setDrag(null), onClick: () => setOpen({ id: s.id }), role: 'button', tabIndex: 0, 'aria-label': s.title, onKeyDown: (e) => { if (e.key === 'Enter') setOpen({ id: s.id }); },
			style: { background: s.repeats_of ? 'transparent' : '#fff', border: (s.repeats_of ? '1px dashed ' : '1px solid ') + 'var(--obc-line-2)', borderRadius: '9px', padding: '9px 10px', display: 'flex', flexDirection: 'column', gap: '5px', cursor: edit ? 'grab' : 'pointer', opacity: drag && drag.id === s.id ? 0.5 : 1 } },
			h('div', { style: { display: 'flex', justifyContent: 'space-between', gap: '6px', alignItems: 'center' } },
				s.repeats_of ? h('span', { className: 'obc-muted obc-small', style: { fontWeight: 700 } }, '↻ ' + __('Herhaling', 'online-basketball-coach')) : s.type && h('span', { style: { fontSize: '11px', fontWeight: 700, color: '#fff', background: s.type.color, borderRadius: '999px', padding: '1px 8px' } }, s.type.name),
				h('span', { className: 'obc-muted obc-small', style: { whiteSpace: 'nowrap' } }, mediaCount(s.media))),
			h('strong', { style: { fontSize: '13px' } }, s.title),
			s.accent && h('span', { className: 'obc-small obc-muted' }, s.accent),
			!s.accent && s.description && h('span', { className: 'obc-small', style: { display: '-webkit-box', WebkitLineClamp: 2, WebkitBoxOrient: 'vertical', overflow: 'hidden' } }, exPlain(s.description)),
			(s.points.length > 0 || s.tags.length > 0) && h('span', { className: 'obc-small obc-muted' }, [s.points.length && plural(s.points.length, __('%d leerpunt', 'online-basketball-coach'), __('%d leerpunten', 'online-basketball-coach')), s.tags.map((x) => '#' + x).join(' ')].filter(Boolean).join(' · ')));
		const close = () => setOpen(null);
		return h('div', { style: { display: 'flex', flexDirection: 'column', gap: '12px', minWidth: 0 } },
			chapter.body && h(Card, null, h('div', { className: 'obc-wiki', dangerouslySetInnerHTML: { __html: chapter.body } })),
			h('div', { className: 'obc-seg', role: 'radiogroup', 'aria-label': __('Weergave', 'online-basketball-coach'), style: { alignSelf: 'flex-start' } }, [['board', __('Per leeftijd', 'online-basketball-coach')], ['matrix', __('Matrix', 'online-basketball-coach')]].map(([k, l]) => h('button', { key: k, type: 'button', role: 'radio', 'aria-checked': mode === k, className: cx('obc-seg__btn', mode === k && 'is-active'), onClick: () => setMode(k) }, l))),
			mode === 'matrix' && h(SkillMatrix, { plan, edit, call, onOpen: (id) => setOpen({ id }) }),
			mode === 'board' && !cats.length && h(Card, null, h(Empty, null, __('Er staan nog geen vaardigheden in de opleidingslijn.', 'online-basketball-coach'))),
			mode === 'board' && h('div', { style: { display: 'flex', gap: '10px', overflowX: 'auto', minWidth: 0, paddingBottom: '6px' } }, cats.map((c) => {
				const list = plan.skills.filter((s) => s.category_id === c.id).sort((x, y) => (x.repeats_of ? 1 : 0) - (y.repeats_of ? 1 : 0) || x.sort - y.sort);
				return h('div', { key: c.id, onDragOver: (e) => { if (edit) { e.preventDefault(); setOver(c.id); } }, onDragLeave: () => setOver(null), onDrop: () => drop(c.id),
					style: { flex: '0 0 220px', background: 'var(--obc-tint)', borderRadius: '10px', padding: '10px', display: 'flex', flexDirection: 'column', gap: '8px', outline: over === c.id ? '2px solid var(--obc-accent)' : 'none' } },
					h('div', { style: { display: 'flex', justifyContent: 'space-between' } }, h('strong', null, c.name), h('span', { className: 'obc-muted obc-small' }, list.length)),
					list.map(card),
					edit && h('button', { type: 'button', className: 'obc-linkbtn', onClick: () => setOpen({ category_id: c.id, edit: true }) }, __('+ Vaardigheid', 'online-basketball-coach')));
			})),
			open && sel && !open.edit && h(SkillView, { key: 'v' + sel.id, extra: h(SkillExercises, { ctx, skillId: (sel.repeats_of ? (plan.skills.find((x) => x.id === sel.repeats_of) || sel) : sel).skill_id }), item: sel.repeats_of ? Object.assign({}, plan.skills.find((x) => x.id === sel.repeats_of) || sel, { accent: sel.accent }) : sel, place: skillPlace(plan, sel), onClose: close, onEdit: edit && (sel.repeats_of || !sel.locked) ? () => setOpen({ id: sel.id, edit: true }) : null, editLabel: sel.repeats_of ? __('Herhaling bewerken', 'online-basketball-coach') : __('Bewerken', 'online-basketball-coach'), onOpen: (rid) => setOpen({ id: rid }), onFilter: onFilter ? (fl) => { setOpen(null); onFilter(fl); } : null }),
			open && open.edit && edit && (!open.id || sel) && h(SkillEditor, { key: 'e' + (open.id || 'new'), plan, skill: sel, category_id: open.category_id, call, onClose: () => setOpen(sel ? { id: sel.id } : null), onDone: (sid) => setOpen(sid ? { id: sid } : null) }));
	}

	const mediaCount = (media) => { const i = media.filter((m) => m.kind === 'image').length, v = media.length - i; return [i && '▣ ' + i, v && '▶ ' + v].filter(Boolean).join(' '); };
	const videoEmbed = (u) => { let m = /^https:\/\/(?:www\.|m\.)?(?:youtube\.com\/(?:watch\?(?:.*&)?v=|embed\/|shorts\/|live\/)|youtu\.be\/)([A-Za-z0-9_-]{11})/.exec(u); if (m) return 'https://www.youtube-nocookie.com/embed/' + m[1]; m = /^https:\/\/(?:www\.|player\.)?vimeo\.com\/(?:video\/)?(\d+)/.exec(u); return m ? 'https://player.vimeo.com/video/' + m[1] : null; };
	const hostOf = (u) => ((/^https?:\/\/([^/?#]+)/.exec(u) || [])[1] || '').replace(/^www\./, '');
	const skillPlace = (plan, s) => {
		const name = (cid) => (plan.categories.find((c) => c.id === cid) || {}).name;
		const start = s.repeats_of ? plan.skills.find((x) => x.id === s.repeats_of) || s : s;
		const reps = plan.skills.filter((x) => x.repeats_of === start.id).map((x) => name(x.category_id));
		return [sprintf(__('Begint in %s', 'online-basketball-coach'), name(start.category_id))].concat(reps.length ? [sprintf(__('herhaald in %s', 'online-basketball-coach'), reps.join(', '))] : []).join(' · ');
	};

	/** Photos from a phone are often larger than the server accepts: scale to at most 1920 px and save as jpg (png stays png when small). */
	const shrinkImage = (file) => new Promise((resolve) => {
		if (!/^image\/(png|jpeg)$/.test(file.type) || typeof document === 'undefined') { resolve(file); return; }
		const src = URL.createObjectURL(file); const img = new Image();
		img.onload = () => {
			URL.revokeObjectURL(src);
			const k = Math.min(1, 1920 / Math.max(img.naturalWidth, img.naturalHeight));
			if (k === 1 && file.size <= 1500000) { resolve(file); return; }
			const png = file.type === 'image/png' && file.size <= 3000000;
			const c = document.createElement('canvas'); c.width = Math.round(img.naturalWidth * k); c.height = Math.round(img.naturalHeight * k);
			const x = c.getContext('2d'); if (!png) { x.fillStyle = '#fff'; x.fillRect(0, 0, c.width, c.height); } x.drawImage(img, 0, 0, c.width, c.height);
			c.toBlob((b) => resolve(b && b.size < file.size ? new File([b], file.name.replace(/\.(png|jpe?g)$/i, '') + (png ? '.png' : '.jpg'), { type: png ? 'image/png' : 'image/jpeg' }) : file), png ? 'image/png' : 'image/jpeg', 0.85);
		};
		img.onerror = () => { URL.revokeObjectURL(src); resolve(file); };
		img.src = src;
	});
	const imageForm = (file) => shrinkImage(file).then((f) => { const fd = new FormData(); fd.append('file', f, f.name); return [fd, f]; });

	/** Overlay window; Escape or a click beside it closes. */
	/** The page behind open windows does not scroll; one shared count, so windows that open and close in any order never leave it locked. */
	let scrollLocks = 0;
	const lockScroll = () => {
		if (scrollLocks++ === 0) { document.body.style.overflow = 'hidden'; document.documentElement.style.overflow = 'hidden'; }
		let done = false;
		return () => { if (done) return; done = true; if (--scrollLocks <= 0) { scrollLocks = 0; document.body.style.overflow = ''; document.documentElement.style.overflow = ''; } };
	};
	/** A window scrolls itself: wheel and touch never reach a theme's own scroll handling (smooth-scroll scripts on the page). */
	const ownScroll = (el) => {
		if (!el || el.tcmOwnScroll) return;
		el.tcmOwnScroll = true;
		const stop = (e) => e.stopPropagation();
		['touchstart', 'touchmove'].forEach((t) => el.addEventListener(t, stop, { passive: true }));
		// A script that cancels the wheel before it gets here (capture phase): scroll the window ourselves.
		el.addEventListener('wheel', (e) => {
			e.stopPropagation();
			if (!e.defaultPrevented || e.ctrlKey) return;
			let n = e.target;
			while (n && n !== el) { if (n.scrollHeight > n.clientHeight + 1 && /auto|scroll/.test(getComputedStyle(n).overflowY)) break; n = n.parentElement; }
			const box = n || el;
			box.scrollTop += e.deltaMode === 1 ? e.deltaY * 40 : e.deltaMode === 2 ? e.deltaY * box.clientHeight : e.deltaY;
		}, { passive: true });
	};
	/** Fixed to the screen by the window itself, above everything, whatever a theme does to the page around it. */
	const OVERLAY_STYLE = { position: 'fixed', left: 0, right: 0, bottom: 0, width: 'auto', height: 'auto', maxHeight: 'none', zIndex: 100000, overflowY: 'auto', transform: 'none' };
	const PORTAL_STYLE = { position: 'static', display: 'block', height: 0, minHeight: 0, margin: 0, padding: 0, background: 'none', transform: 'none', filter: 'none', contain: 'none', overflow: 'visible', zIndex: 'auto' };
	/** Fixed windows go straight under <body>, so a theme container (transform, stacking) cannot hold them in. */
	const toBody = (el) => (wp.element.createPortal && document.body ? wp.element.createPortal(h('div', { className: 'obc-app obc-portal', style: PORTAL_STYLE }, el), document.body) : el);

	function Dialog({ title, eyebrow, onClose, children, foot, narrow, top }) {
		const closeRef = useRef(onClose);
		closeRef.current = onClose;
		useEffect(() => {
			const key = (e) => { if (e.key === 'Escape') closeRef.current(); };
			const unlock = lockScroll();
			document.addEventListener('keydown', key);
			return () => { document.removeEventListener('keydown', key); unlock(); };
		}, []);
		return h('div', { className: 'obc-dialog', 'data-lenis-prevent': '', ref: ownScroll, style: top ? { zIndex: 100000 } : undefined, onMouseDown: (e) => { if (e.target === e.currentTarget) onClose(); } },
			h('div', { className: cx('obc-dialog__box', narrow && 'obc-dialog__box--narrow'), role: 'dialog', 'aria-modal': 'true', 'aria-label': typeof title === 'string' ? title : undefined },
				h('div', { className: 'obc-dialog__head' },
					h('div', { style: { display: 'flex', flexDirection: 'column', gap: '6px', minWidth: 0 } }, eyebrow && h('div', { className: 'obc-dialog__eyebrow' }, eyebrow), h('h2', { className: 'obc-dialog__title' }, title)),
					h(Btn, { size: 'sm', kind: 'ghost', onClick: onClose, 'aria-label': __('Sluiten', 'online-basketball-coach') }, '×')),
				children,
				foot && h('div', { className: 'obc-dialog__foot' }, foot)));
	}

	/** Images and videos of a skill. With onAdd the list is editable: upload images, paste a video link, reorder, remove. */
	function SkillMediaList({ media, busy, onAdd, onRemove, onMove, onError, onDiagram }) {
		const [url, setUrl] = useState('');
		const [play, setPlay] = useState(null);
		const [zoom, setZoom] = useState(null);
		const imgs = media.filter((m) => m.kind === 'image').map((m) => m.url);
		const [drag, setDrag] = useState(null);
		const [over, setOver] = useState(null);
		const endDrag = () => { setDrag(null); setOver(null); };
		const dropAt = (i) => { if (drag != null && drag !== i) onMove(drag, i).catch(() => {}); endDrag(); };
		const fileRef = useRef(null);
		const edit = !!onAdd;
		const pick = () => {
			const files = fileRef.current ? Array.from(fileRef.current.files || []) : [];
			files.reduce((p, file) => p.then(() => imageForm(file).then(([fd, f]) => onAdd(fd, f))), Promise.resolve()).then(() => { if (fileRef.current) fileRef.current.value = ''; }, () => { if (fileRef.current) fileRef.current.value = ''; });
		};
		const addUrl = () => { const u = url.trim(); if (!u) return; if (!/^https:\/\/\S+\.\S+/i.test(u)) { onError && onError({ message: __('Vul een volledige link in, beginnend met https://.', 'online-basketball-coach') }); return; } onAdd({ url: u }).then(() => setUrl(''), () => {}); };
		const frame = { position: 'relative', paddingTop: '56.25%', borderRadius: '10px', overflow: 'hidden', background: 'var(--obc-ink)' };
		return h('div', { style: { display: 'flex', flexDirection: 'column', gap: '12px' } },
			zoom != null && zoom >= 0 && h(ImageZoom, { list: imgs, start: zoom, onClose: () => setZoom(null) }),
			edit && media.length > 1 && h('span', { className: 'obc-muted obc-small' }, __('Sleep om de volgorde te wijzigen. De eerste staat bovenaan.', 'online-basketball-coach')),
			media.map((m, i) => h('div', { key: i + '-' + m.url, draggable: edit && !busy, onDragStart: edit ? (e) => { setDrag(i); e.dataTransfer.effectAllowed = 'move'; try { e.dataTransfer.setData('text/plain', String(i)); } catch (x) { /* old browsers */ } } : undefined, onDragOver: edit ? (e) => { if (drag != null) { e.preventDefault(); setOver(i); } } : undefined, onDrop: edit ? (e) => { e.preventDefault(); dropAt(i); } : undefined, onDragEnd: edit ? endDrag : undefined,
				style: { display: 'flex', flexDirection: 'column', gap: '6px', cursor: edit ? 'grab' : null, opacity: drag === i ? 0.4 : 1, outline: edit && over === i && drag !== i ? '2px solid var(--obc-accent)' : 'none', outlineOffset: '3px', borderRadius: '10px' } },
				m.kind === 'image'
					? (edit ? h('img', { src: m.url, alt: sprintf(__('Afbeelding %d', 'online-basketball-coach'), i + 1), draggable: false, style: { width: '100%', display: 'block', borderRadius: '10px', background: 'var(--obc-tint)' } }) : h('button', { type: 'button', onClick: () => setZoom(imgs.indexOf(m.url)), 'aria-label': sprintf(__('Afbeelding %d vergroten', 'online-basketball-coach'), i + 1), style: { padding: 0, border: 0, background: 'none', cursor: 'zoom-in', display: 'block', width: '100%' } }, h('img', { src: m.url, alt: sprintf(__('Afbeelding %d', 'online-basketball-coach'), i + 1), loading: 'lazy', style: { width: '100%', display: 'block', borderRadius: '10px', background: 'var(--obc-tint)' } })))
					: play === i && m.embed
						? h('div', { style: frame }, h('iframe', { src: m.embed + '?autoplay=1', title: sprintf(__('Video %d', 'online-basketball-coach'), i + 1), allow: 'autoplay; fullscreen; picture-in-picture', allowFullScreen: true, style: { position: 'absolute', inset: 0, width: '100%', height: '100%', border: 0 } }))
						: m.embed
							? h('button', { type: 'button', onClick: () => setPlay(i), 'aria-label': sprintf(__('Video %d afspelen', 'online-basketball-coach'), i + 1), style: Object.assign({}, frame, { border: 0, cursor: 'pointer', width: '100%', display: 'block' }) },
								h('span', { style: { position: 'absolute', inset: 0, display: 'flex', flexDirection: 'column', alignItems: 'center', justifyContent: 'center', gap: '8px', color: '#fff' } },
									h('span', { 'aria-hidden': 'true', style: { width: '54px', height: '54px', borderRadius: '50%', background: 'var(--obc-accent)', display: 'flex', alignItems: 'center', justifyContent: 'center', fontSize: '20px', paddingLeft: '4px' } }, '▶'),
									h('span', { className: 'obc-small', style: { opacity: 0.85 } }, m.host)))
							: h('a', { href: m.url, target: '_blank', rel: 'noopener noreferrer', style: { display: 'flex', alignItems: 'center', gap: '10px', border: '1px solid var(--obc-line-2)', borderRadius: '10px', padding: '10px 12px', minWidth: 0, textDecoration: 'none', color: 'var(--obc-ink)' } },
								h('span', { 'aria-hidden': 'true', style: { color: 'var(--obc-accent)' } }, '▶'),
								h('span', { style: { display: 'flex', flexDirection: 'column', minWidth: 0 } }, h('strong', { className: 'obc-small' }, __('Video openen', 'online-basketball-coach')), h('span', { className: 'obc-small obc-muted', style: { overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' } }, m.host || m.url))),
				edit && h('span', { className: 'obc-inline' },
					h('span', { 'aria-hidden': 'true', className: 'obc-muted', title: __('Slepen', 'online-basketball-coach'), style: { cursor: 'grab', fontSize: '16px', padding: '0 4px' } }, '⠿'),
					i > 0 && h(Btn, { size: 'sm', kind: 'ghost', disabled: busy, 'aria-label': __('Naar voren', 'online-basketball-coach'), onClick: () => onMove(i, i - 1).catch(() => {}) }, '↑'),
					i < media.length - 1 && h(Btn, { size: 'sm', kind: 'ghost', disabled: busy, 'aria-label': __('Naar achteren', 'online-basketball-coach'), onClick: () => onMove(i, i + 1).catch(() => {}) }, '↓'),
					m.diagram && onDiagram && h(Btn, { size: 'sm', kind: 'ghost', disabled: busy, onClick: () => onDiagram(i) }, __('Diagram bewerken', 'online-basketball-coach')),
					h(Btn, { size: 'sm', kind: 'ghost', disabled: busy, onClick: () => window.confirm(m.kind === 'image' ? __('Deze afbeelding verwijderen?', 'online-basketball-coach') : __('Deze video verwijderen?', 'online-basketball-coach')) && onRemove(i).catch(() => {}) }, __('Verwijderen', 'online-basketball-coach'))))),
			edit && h('div', { style: { display: 'flex', flexDirection: 'column', gap: '10px', border: '1px dashed var(--obc-line-2)', borderRadius: '10px', padding: '12px' } },
				h('label', { className: 'obc-field' }, h('span', { className: 'obc-field__label' }, __('Afbeelding uploaden (png of jpg)', 'online-basketball-coach')), h('input', { type: 'file', ref: fileRef, accept: '.png,.jpg,.jpeg', multiple: true, disabled: busy, onChange: pick })),
				h('div', { className: 'obc-field' }, h('span', { className: 'obc-field__label' }, __('Videolink', 'online-basketball-coach')),
					h('span', { style: { display: 'flex', gap: '6px' } },
						h('input', { className: 'obc-input', type: 'url', value: url, placeholder: 'https://www.youtube.com/…', onChange: (e) => setUrl(e.target.value), onKeyDown: (e) => { if (e.key === 'Enter') { e.preventDefault(); addUrl(); } }, 'aria-label': __('Videolink', 'online-basketball-coach'), style: { flex: 1, minWidth: 0 } }),
						h(Btn, { disabled: busy || !url.trim(), onClick: addUrl }, __('Toevoegen', 'online-basketball-coach'))),
					h('span', { className: 'obc-muted obc-small' }, __('YouTube en Vimeo spelen in de app af; andere links openen in een nieuw tabblad.', 'online-basketball-coach')))));
	}

	/** Staged images and videos for a skill that does not exist yet; uploaded after saving. */
	function usePendingMedia() {
		const [list, setList] = useState([]);
		const shown = list.map((p) => (p.file ? { kind: 'image', url: p.preview } : { kind: 'video', url: p.data.url, embed: videoEmbed(p.data.url), host: hostOf(p.data.url) }));
		const handlers = {
			onAdd: (data, file) => { setList((l) => l.concat([file ? { data, file, preview: URL.createObjectURL(file) } : { data }])); return Promise.resolve(); },
			onRemove: (n) => { setList((l) => l.filter((_, i) => i !== n)); return Promise.resolve(); },
			onMove: (n, pos) => { setList((l) => { const c = l.slice(); const [x] = c.splice(n, 1); c.splice(pos, 0, x); return c; }); return Promise.resolve(); },
		};
		const upload = (send) => list.reduce((p, x) => p.then(() => send(x.data)), Promise.resolve());
		return { list, shown, handlers, upload };
	}

	const PointList = ({ points }) => h('ol', { style: { margin: 0, padding: 0, listStyle: 'none', display: 'flex', flexDirection: 'column', gap: '8px' } }, points.map((x, i) => h('li', { key: i, style: { display: 'flex', gap: '10px', alignItems: 'flex-start', lineHeight: 1.5 } },
		h('span', { 'aria-hidden': 'true', style: { flex: 'none', width: '24px', height: '24px', borderRadius: '50%', background: 'var(--obc-accent-soft)', color: 'var(--obc-accent-text)', fontWeight: 700, fontSize: '12px', display: 'flex', alignItems: 'center', justifyContent: 'center', marginTop: '1px' } }, i + 1),
		h('span', null, x))));

	/** Reading a skill (what a trainer sees). Editors go on with Bewerken. */
	function SkillView({ item, place, onClose, onEdit, editLabel, onFilter, onOpen, extra }) {
		const has = item.media.length > 0;
		const [tab, setTab] = useState('text');
		const pill = { fontSize: '11px', fontWeight: 700, color: '#fff', background: item.type ? item.type.color : null, borderRadius: '999px', padding: '2px 9px', border: 0, fontFamily: 'inherit', lineHeight: 1.5 };
		const chip = { border: '1px solid var(--obc-line-2)', borderRadius: '999px', padding: '2px 10px', background: 'transparent', color: 'var(--obc-ink-2)', font: 'inherit', fontSize: '13px' };
		const sec = (t, el) => h('section', { style: { display: 'flex', flexDirection: 'column', gap: '10px' } }, h('h3', { className: 'obc-dialog__label' }, t), el);
		return h(Dialog, {
			title: item.title, onClose,
			eyebrow: h('span', { style: { display: 'flex', gap: '8px', alignItems: 'center', flexWrap: 'wrap' } },
				item.type && (onFilter ? h('button', { type: 'button', title: sprintf(__('Alle vaardigheden in %s', 'online-basketball-coach'), item.type.name), onClick: () => onFilter({ type: item.type.id }), style: Object.assign({ cursor: 'pointer', fontSize: '11px', fontWeight: 700 }, pill) }, item.type.name) : h('span', { style: pill }, item.type.name)),
				item.source && skillSourceBadge(item),
				place && h('span', { className: 'obc-muted obc-small' }, place)),
			foot: h(Fragment, null, onEdit && h(Btn, { kind: 'primary', onClick: onEdit }, editLabel || __('Bewerken', 'online-basketball-coach')), !onEdit && item.locked && h('span', { className: 'obc-muted obc-small' }, __('Uit de centrale bank: alleen de sitebeheerder past deze vaardigheid aan.', 'online-basketball-coach')), h('span', { style: { flex: 1 } }), h(Btn, { onClick: onClose }, __('Sluiten', 'online-basketball-coach'))),
		},
			h('div', { className: cx('obc-dialog__body', !has && 'obc-dialog__body--single') },
				// Tabs instead of one long column: explanation, learning points, exercises and related skills.
				h('div', { style: { display: 'flex', flexDirection: 'column', gap: '18px', minWidth: 0 } },
					(() => {
						const tabs = [['text', __('Uitleg', 'online-basketball-coach')], item.points.length > 0 && ['points', sprintf(__('Leerpunten (%d)', 'online-basketball-coach'), item.points.length)], extra && ['ex', __('Oefeningen', 'online-basketball-coach')], item.related && item.related.length > 0 && ['rel', sprintf(__('Gerelateerd (%d)', 'online-basketball-coach'), item.related.length)]].filter(Boolean);
						return tabs.length > 1 && h(Tabs, { tabs, value: tabs.some((x) => x[0] === tab) ? tab : 'text', onChange: setTab });
					})(),
					tab === 'text' && h(Fragment, null,
					item.accent && h('div', { style: { background: 'var(--obc-accent-soft)', borderRadius: '10px', padding: '12px 14px', display: 'flex', flexDirection: 'column', gap: '2px' } }, h('span', { className: 'obc-small', style: { fontWeight: 700, color: 'var(--obc-accent-text)' } }, '↻ ' + __('Accent in deze leeftijdscategorie', 'online-basketball-coach')), h('span', null, item.accent)),
					item.description && exPlain(item.description) && h('div', { className: 'obc-wiki', style: { lineHeight: 1.65, fontSize: '16px', maxWidth: '68ch' }, dangerouslySetInnerHTML: { __html: readHtml(item.description) } }),
						!item.description && !item.accent && h('p', { className: 'obc-muted', style: { margin: 0 } }, item.points.length ? __('Geen uitleg; zie de leerpunten.', 'online-basketball-coach') : __('Nog geen beschrijving of leerpunten.', 'online-basketball-coach')),
					item.parent && sec(__('Onderdeel van', 'online-basketball-coach'), onOpen ? h('button', { type: 'button', className: 'obc-linkbtn', style: { textAlign: 'left', fontWeight: 600 }, onClick: () => onOpen(item.parent.id) }, '↑ ' + item.parent.title) : h('span', null, item.parent.title)),
					item.children && item.children.length > 0 && sec(__('Onderdelen', 'online-basketball-coach'), h('ul', { style: { margin: 0, padding: 0, listStyle: 'none', display: 'flex', flexDirection: 'column', gap: '6px' } }, item.children.map((c) => h('li', { key: c.id }, onOpen ? h('button', { type: 'button', className: 'obc-linkbtn', style: { textAlign: 'left', fontWeight: 600 }, onClick: () => onOpen(c.id) }, '↳ ' + c.title) : h('span', null, c.title))))),
					item.tags.length > 0 && h('div', { style: { display: 'flex', gap: '6px', flexWrap: 'wrap' } }, item.tags.map((t) => onFilter
						? h('button', { key: t, type: 'button', title: sprintf(__('Alle vaardigheden met #%s', 'online-basketball-coach'), t), onClick: () => onFilter({ tag: t }), style: Object.assign({ cursor: 'pointer' }, chip) }, '#' + t)
						: h('span', { key: t, style: chip }, '#' + t)))),
					tab === 'points' && h(PointList, { points: item.points }),
					tab === 'ex' && extra,
					tab === 'rel' && h('ul', { style: { margin: 0, padding: 0, listStyle: 'none', display: 'flex', flexDirection: 'column', gap: '6px' } }, item.related.map((r) => h('li', { key: r.library_id || r.id },
						r.id && onOpen ? h('button', { type: 'button', className: 'obc-linkbtn', style: { textAlign: 'left', fontWeight: 600 }, onClick: () => onOpen(r.id) }, '→ ' + r.title) : h('span', null, r.title, h('span', { className: 'obc-muted obc-small' }, ' · ' + __('niet in dit plan', 'online-basketball-coach'))))))),
				has && h('div', { style: { minWidth: 0 } }, h(SkillMediaList, { media: item.media }))));
	}

	/** Content fields shared by the plan and the library editor. */
	/** Picks related skills (library ids) from a list. */
	function RelatedPicker({ options, value, onChange }) {
		const byId = {}; options.forEach((o) => { byId[o.id] = o; });
		const rest = options.filter((o) => value.indexOf(o.id) < 0);
		return h('div', { className: 'obc-field' }, h('span', { className: 'obc-field__label' }, __('Gerelateerde vaardigheden', 'online-basketball-coach')),
			value.length > 0 && h('div', { style: { display: 'flex', gap: '6px', flexWrap: 'wrap' } }, value.map((id) => h('span', { key: id, style: { display: 'inline-flex', alignItems: 'center', gap: '4px', background: 'var(--obc-tint)', borderRadius: '999px', padding: '3px 4px 3px 10px', fontSize: '13px' } },
				(byId[id] || {}).title || '?',
				h('button', { type: 'button', className: 'obc-iconbtn', 'aria-label': sprintf(__('%s verwijderen', 'online-basketball-coach'), (byId[id] || {}).title || ''), onClick: () => onChange(value.filter((x) => x !== id)), style: { width: '22px', height: '22px' } }, '×')))),
			rest.length > 0 ? h('select', { className: 'obc-input', value: '', onChange: (e) => { if (e.target.value) onChange(value.concat([+e.target.value])); }, 'aria-label': __('Gerelateerde vaardigheid toevoegen', 'online-basketball-coach') }, h('option', { value: '' }, __('+ Vaardigheid koppelen…', 'online-basketball-coach')), byName(rest, 'title').map((o) => h('option', { key: o.id, value: o.id }, o.title)))
				: !value.length && h('span', { className: 'obc-muted obc-small' }, __('Er zijn nog geen andere vaardigheden in de bibliotheek.', 'online-basketball-coach')),
			h('span', { className: 'obc-muted obc-small' }, __('De koppeling geldt twee kanten op. In het plan klik je door naar de gekoppelde vaardigheid.', 'online-basketball-coach')));
	}

	function SkillFields({ bind, types, lead, related, desc }) {
		const label = (t, el, hint) => h('label', { className: 'obc-field' }, h('span', { className: 'obc-field__label' }, t), el, hint && h('span', { className: 'obc-muted obc-small' }, hint));
		return h(Fragment, null,
			lead,
			label(__('Naam', 'online-basketball-coach'), h('input', Object.assign({ className: 'obc-input', required: true, maxLength: 160, placeholder: __('Bijv. Lay-up vanaf beide kanten', 'online-basketball-coach') }, bind('title')))),
			h('div', { style: { display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(180px, 1fr))', gap: '12px', alignItems: 'start' } },
				label(__('Vaardigheidscategorie', 'online-basketball-coach'), h('select', Object.assign({ className: 'obc-input' }, bind('type_id')), h('option', { value: '' }, '—'), types.map((x) => h('option', { key: x.id, value: x.id }, x.name)))),
				label(__('Tags', 'online-basketball-coach'), h('input', Object.assign({ className: 'obc-input', placeholder: __('aanval, samenspel', 'online-basketball-coach') }, bind('tags'))), __('Scheid tags met een komma.', 'online-basketball-coach'))),
			h(RichField, { full: true, label: __('Beschrijving', 'online-basketball-coach'), value: desc.value, onChange: desc.onChange, placeholder: __('Wat leert de speler en hoe ziet het eruit?', 'online-basketball-coach') }),
			label(__('Leerpunten', 'online-basketball-coach'), h('textarea', Object.assign({ className: 'obc-input', rows: 5, placeholder: __('Eén leerpunt per regel', 'online-basketball-coach') }, bind('points'))), __('Eén per regel. Ze staan als genummerde lijst bij de vaardigheid.', 'online-basketball-coach')),
			related && h(RelatedPicker, related));
	}

	const optional = (t) => h('span', { style: { display: 'flex', gap: '8px', alignItems: 'baseline' } }, h('h3', { className: 'obc-dialog__label' }, t), h('span', { className: 'obc-muted obc-small' }, __('optioneel', 'online-basketball-coach')));

	/** Add or edit a skill in a draft plan: content (goes to the library), age category, repetitions, images and videos. */
	function SkillEditor({ plan, skill, category_id, call, onClose, onDone }) {
		const rep = !!(skill && skill.repeats_of);
		const orig = rep ? plan.skills.find((s) => s.id === skill.repeats_of) : null;
		const base = orig || skill;
		const [f, bind, setF] = useForm(skill ? { title: base.title, type_id: base.type ? base.type.id : '', category_id: skill.category_id, tags: base.tags.join(', '), description: base.description, points: base.points.join('\n'), related: base.related.map((r) => r.library_id), accent: skill.accent || '' } : { library_id: '', title: '', type_id: plan.types[0] ? plan.types[0].id : '', category_id, tags: '', description: '', points: '', related: [], accent: '' });
		const relOptions = (plan.library || []).filter((l) => !base || l.id !== base.library_id).map((l) => ({ id: l.id, title: l.title }));
		const avail = skill ? [] : (plan.library || []).filter((l) => !plan.skills.some((s) => !s.repeats_of && s.library_id === l.id));
		const [busy, setBusy] = useState(false);
		const [err, setErr] = useState(null);
		const pend = usePendingMedia();
		const idx = (cid) => plan.categories.findIndex((c) => c.id === cid);
		const later = skill && !rep ? plan.categories.filter((c) => idx(c.id) > idx(skill.category_id)) : [];
		const reps = skill ? plan.skills.filter((s) => s.repeats_of === skill.id) : [];
		const fromLib = !skill && !!f.library_id;
		const go = (p) => { setBusy(true); setErr(null); return p.then((r) => { setBusy(false); return r; }, (e) => { setBusy(false); setErr(e); throw e; }); };
		const mpath = (sid) => '/skills/' + sid + '/media';
		const save = () => {
			const data = rep ? { accent: f.accent, category_id: +f.category_id } : fromLib ? { skill_id: +f.library_id, category_id: +f.category_id } : { title: f.title, type_id: f.type_id || null, category_id: +f.category_id, tags: f.tags, description: f.description, points: f.points, related: f.related };
			if (skill) { go(call('/skills/' + skill.id, 'PATCH', data)).then(() => onDone(skill.id), () => {}); return; }
			go(call('/skills', 'POST', data)).then((r) => {
				if (fromLib || !pend.list.length) return onDone(r.skill_id);
				setBusy(true);
				return pend.upload((d) => call(mpath(r.skill_id), 'POST', d)).then(() => onDone(r.skill_id), (e) => { window.alert(__('De vaardigheid is opgeslagen, maar niet alle afbeeldingen en video’s konden worden toegevoegd.', 'online-basketball-coach') + (e && e.message ? '\n\n' + e.message : '')); onDone(r.skill_id); });
			}, () => {});
		};
		const label = (t, el) => h('label', { className: 'obc-field' }, h('span', { className: 'obc-field__label' }, t), el);
		const section = (head, ...kids) => h('section', { style: { display: 'flex', flexDirection: 'column', gap: '12px' } }, head, ...kids);
		const head = (t) => h('h3', { className: 'obc-dialog__label' }, t);
		const title = skill ? (rep ? sprintf(__('Herhaling van %s', 'online-basketball-coach'), base.title) : __('Vaardigheid bewerken', 'online-basketball-coach')) : __('Nieuwe vaardigheid', 'online-basketball-coach');
		return h(Dialog, {
			title, eyebrow: h('span', { className: 'obc-muted obc-small' }, plan.title), onClose,
			foot: h(Fragment, null,
				skill && h(Btn, { kind: 'danger', disabled: busy, onClick: () => window.confirm(rep ? __('Deze herhaling verwijderen?', 'online-basketball-coach') : __('Deze vaardigheid en haar herhalingen uit het plan halen? In de bibliotheek blijft ze staan.', 'online-basketball-coach')) && go(call('/skills/' + skill.id, 'DELETE')).then(() => onDone(null), () => {}) }, rep ? __('Herhaling verwijderen', 'online-basketball-coach') : __('Uit het plan halen', 'online-basketball-coach')),
				h('span', { style: { flex: 1 } }),
				h(Btn, { kind: 'ghost', onClick: onClose }, __('Annuleren', 'online-basketball-coach')),
				h(Btn, { kind: 'primary', disabled: busy || (!rep && !fromLib && !f.title.trim()), onClick: save }, busy ? __('Bezig…', 'online-basketball-coach') : skill ? __('Opslaan', 'online-basketball-coach') : __('Toevoegen', 'online-basketball-coach'))),
		},
			h('div', { style: { padding: '0 24px' } }, h(ErrorNote, { error: err, onClose: () => setErr(null) })),
			h('div', { className: 'obc-dialog__body' },
				h('div', { style: { display: 'flex', flexDirection: 'column', gap: '14px', minWidth: 0 } },
					rep
						? h(Fragment, null, h('p', { className: 'obc-hint', style: { margin: 0 } }, __('Een herhaling toont altijd de actuele inhoud van de vaardigheid. Geef aan waar in deze leeftijdscategorie de nadruk ligt.', 'online-basketball-coach')), label(__('Accent', 'online-basketball-coach'), h('input', Object.assign({ className: 'obc-input', maxLength: 255, placeholder: __('Bijv. onder druk, met de zwakke hand', 'online-basketball-coach') }, bind('accent')))))
						: h(Fragment, null,
							avail.length > 0 && label(__('Uit de bibliotheek', 'online-basketball-coach'), h('select', Object.assign({ className: 'obc-input' }, bind('library_id')), h('option', { value: '' }, __('— nieuwe vaardigheid —', 'online-basketball-coach')), byName(avail, 'title').map((l) => h('option', { key: l.id, value: l.id }, l.title)))),
							fromLib ? h('p', { className: 'obc-hint', style: { margin: 0 } }, __('De inhoud, afbeeldingen en video’s komen uit de bibliotheek.', 'online-basketball-coach'))
								: h(SkillFields, { bind, types: plan.types, desc: { value: f.description, onChange: (v) => setF((o) => Object.assign({}, o, { description: v })) }, related: { options: relOptions, value: f.related, onChange: (v) => setF(Object.assign({}, f, { related: v })) }, lead: skill && h('p', { className: 'obc-hint', style: { margin: 0 } }, __('Wijzigingen gelden ook in de bibliotheek en in andere concepten. Een vastgesteld plan verandert niet.', 'online-basketball-coach')) }))),
				h('div', { style: { display: 'flex', flexDirection: 'column', gap: '22px', minWidth: 0 } },
					section(head(__('Leeftijdscategorie', 'online-basketball-coach')),
						h('select', Object.assign({ className: 'obc-input', 'aria-label': __('Leeftijdscategorie', 'online-basketball-coach') }, bind('category_id')), plan.categories.filter((c) => !rep || idx(c.id) > idx(orig.category_id)).map((c) => h('option', { key: c.id, value: c.id }, c.name))),
						later.length > 0 && h('div', { style: { display: 'flex', flexDirection: 'column', gap: '4px' } }, h('span', { className: 'obc-field__label' }, __('Herhalen in', 'online-basketball-coach')),
							later.map((c) => { const r = reps.find((x) => x.category_id === c.id); return h(Check, { key: c.id, label: c.name + (r && r.accent ? ' · ' + r.accent : ''), checked: !!r, disabled: busy, onChange: (v) => go(v ? call('/skills/' + skill.id + '/repeat', 'POST', { category_id: c.id }) : call('/skills/' + r.id, 'DELETE')).catch(() => {}) }); }),
							h('span', { className: 'obc-muted obc-small' }, __('Een accent per herhaling zet je door de herhaling in het overzicht aan te klikken.', 'online-basketball-coach')))),
					!rep && !fromLib && section(optional(__('Afbeeldingen en video’s', 'online-basketball-coach')),
						skill
							? h(SkillMediaList, { media: base.media, busy, onError: setErr, onAdd: (d) => go(call(mpath(skill.id), 'POST', d)), onRemove: (n) => go(call(mpath(skill.id) + '/' + n, 'DELETE')), onMove: (n, pos) => go(call(mpath(skill.id) + '/' + n, 'PATCH', { position: pos })) })
							: h(SkillMediaList, Object.assign({ media: pend.shown, busy, onError: setErr }, pend.handlers)),
						h('span', { className: 'obc-muted obc-small' }, skill ? __('Afbeeldingen en video’s worden direct opgeslagen.', 'online-basketball-coach') : __('Je kunt ook zonder opslaan; ze worden toegevoegd zodra je de vaardigheid opslaat.', 'online-basketball-coach'))),
					rep && base.media.length > 0 && h('span', { className: 'obc-muted obc-small' }, mediaCount(base.media) + ' · ' + __('uit de vaardigheid zelf', 'online-basketball-coach')))));
	}

	function PlanImportForm({ ctx, onCancel, onDone }) {
		const [prev, setPrev] = useState(null);
		const [rows, setRows] = useState([]);
		const [busy, setBusy] = useState(false);
		const [err, setErr] = useState(null);
		const fileRef = useRef(null);
		const read = () => { const file = fileRef.current && fileRef.current.files[0]; if (!file) return; const fd = new FormData(); fd.append('file', file); setBusy(true); setErr(null);
			docReq(ctx, '/plan/import', 'POST', fd).then((r) => { setBusy(false); setPrev(r); setRows(r.sections.map((s) => ({ index: s.index, include: true, title: s.title }))); }, (e) => { setBusy(false); setErr(e); }); };
		const apply = () => { setBusy(true); api(ctx.base + '/plan/import/apply', { method: 'POST', data: { token: prev.token, sections: rows } }).then(onDone, (e) => { setBusy(false); setErr(e); }); };
		const setRow = (i, k, v) => setRows(rows.map((r, n) => (n === i ? Object.assign({}, r, { [k]: v }) : r)));
		return h(Card, { title: __('Plan importeren uit Word', 'online-basketball-coach') },
			h(ErrorNote, { error: err, onClose: () => setErr(null) }),
			!prev ? h(Fragment, null,
				h('p', { className: 'obc-hint' }, __('Kies een .docx-bestand. Het wordt verdeeld bij de kopjes (Kop 1, of Kop 2). Opsommingen en tabellen gaan mee, afbeeldingen niet. Er verandert nog niets.', 'online-basketball-coach')),
				h('div', { className: 'obc-inline' }, h('input', { type: 'file', ref: fileRef, accept: '.docx', 'aria-label': __('Word-bestand', 'online-basketball-coach') }), h(Btn, { kind: 'primary', disabled: busy, onClick: read }, busy ? __('Bezig…', 'online-basketball-coach') : __('Bekijken', 'online-basketball-coach')), h(Btn, { kind: 'ghost', onClick: onCancel }, __('Annuleren', 'online-basketball-coach'))))
			: h(Fragment, null,
				h('p', { className: 'obc-hint' }, sprintf(__('%1$s · %2$d onderdelen herkend. Kies wat je overneemt en geef het onderdeel eventueel een andere titel.', 'online-basketball-coach'), prev.filename, prev.sections.length)),
				h('datalist', { id: 'obc-plan-chapters' }, prev.chapters.map((c) => h('option', { key: c, value: c }))),
				h('ul', { className: 'obc-list' }, prev.sections.map((s, i) => h('li', { key: s.index, className: 'obc-list__row' },
					h(Check, { label: '', checked: rows[i].include, onChange: (v) => setRow(i, 'include', v) }),
					h('span', { className: 'obc-evlist__main', style: { flex: 1 } }, h('input', { className: 'obc-input obc-input--sm', list: 'obc-plan-chapters', value: rows[i].title, disabled: !rows[i].include, onChange: (e) => setRow(i, 'title', e.target.value), 'aria-label': __('Titel', 'online-basketball-coach') }), h('span', { className: 'obc-muted obc-small' }, s.preview + (s.chars > 160 ? '…' : '')))))),
				h('div', { className: 'obc-actions' }, h(Btn, { kind: 'primary', disabled: busy || !rows.some((r) => r.include), onClick: apply }, __('Importeren als concept', 'online-basketball-coach')), h(Btn, { kind: 'ghost', onClick: onCancel }, __('Annuleren', 'online-basketball-coach')))));
	}

	function SkillMatrix({ plan, edit, call, onOpen }) {
		const [q, setQ] = useState('');
		const [only, setOnly] = useState(false);
		const [busy, setBusy] = useState(null);
		const cats = plan.categories;
		const rank = (cid) => cats.findIndex((c) => c.id === cid);
		const origs = plan.skills.filter((s) => !s.repeats_of);
		const tIdx = (t) => (t ? plan.types.findIndex((x) => x.id === t.id) : 999);
		const term = q.trim().toLowerCase();
		const rows = (edit
			? (plan.library || []).map((l) => ({ key: 'l' + l.id, lid: l.id, title: l.title, type: plan.types.find((t) => t.id === l.type_id) || null, o: origs.find((s) => s.library_id === l.id) || null }))
				.concat(origs.filter((s) => !s.library_id).map((s) => ({ key: 's' + s.id, lid: null, title: s.title, type: s.type, o: s })))
			: origs.map((s) => ({ key: 's' + s.id, lid: s.library_id, title: s.title, type: s.type, o: s })))
			.filter((r) => (!only || r.o) && (!term || r.title.toLowerCase().indexOf(term) >= 0))
			.sort((a, b) => tIdx(a.type) - tIdx(b.type) || collator.compare(a.title, b.title));
		const state = (r, c) => (!r.o ? '' : r.o.category_id === c.id ? 'start' : plan.skills.some((s) => s.repeats_of === r.o.id && s.category_id === c.id) ? 'repeat' : '');
		const hint = (r, c, st) => (st === 'start' ? sprintf(__('%s begint hier. Klik om uit het plan te halen.', 'online-basketball-coach'), r.title) : st === 'repeat' ? sprintf(__('Herhaling in %s. Klik om te verwijderen.', 'online-basketball-coach'), c.name) : !r.o ? sprintf(__('Laten beginnen in %s', 'online-basketball-coach'), c.name) : rank(c.id) > rank(r.o.category_id) ? sprintf(__('Herhalen in %s', 'online-basketball-coach'), c.name) : sprintf(__('Verplaatsen naar %s', 'online-basketball-coach'), c.name));
		const toggle = (r, c, st) => {
			if (st === 'start' && plan.skills.some((s) => s.repeats_of === r.o.id) && !window.confirm(sprintf(__('"%s" met de herhalingen uit het plan halen?', 'online-basketball-coach'), r.title))) return;
			setBusy(r.key + '-' + c.id);
			call('/cells', 'POST', { skill_id: r.lid, category_id: c.id, on: !st }).then(() => setBusy(null), () => setBusy(null));
		};
		const mark = (r, st) => (st === 'start' ? h('span', { 'aria-hidden': 'true', style: { color: r.type ? r.type.color : 'var(--obc-accent)', fontSize: '16px', lineHeight: 1 } }, '●') : st === 'repeat' ? h('span', { 'aria-hidden': 'true', className: 'obc-muted', style: { fontWeight: 700 } }, '↻') : h('span', { 'aria-hidden': 'true', style: { color: 'var(--obc-line-2)' } }, '·'));
		const sticky = { position: 'sticky', left: 0, background: '#fff', zIndex: 1, textAlign: 'left' };
		return h(Card, { pad: false },
			h('div', { className: 'obc-card__body', style: { display: 'flex', gap: '12px', flexWrap: 'wrap', alignItems: 'center' } },
				h('input', { className: 'obc-input obc-input--sm', type: 'search', value: q, onChange: (e) => setQ(e.target.value), placeholder: __('Zoek een vaardigheid', 'online-basketball-coach'), 'aria-label': __('Zoeken', 'online-basketball-coach'), style: { maxWidth: '240px' } }),
				edit && h(Check, { label: __('Alleen wat in het plan staat', 'online-basketball-coach'), checked: only, onChange: setOnly }),
				h('span', { className: 'obc-muted obc-small' }, edit ? __('● begint hier · ↻ herhaling. Klik een cel om te koppelen; een cel vóór het begin verplaatst de vaardigheid.', 'online-basketball-coach') : __('● begint hier · ↻ herhaling', 'online-basketball-coach'))),
			!rows.length
				? h(Empty, null, edit && !(plan.library || []).length ? __('De bibliotheek is nog leeg. Voeg vaardigheden toe of importeer ze uit Excel onder Vaardighedenbibliotheek.', 'online-basketball-coach') : __('Geen vaardigheden gevonden.', 'online-basketball-coach'))
				: h('div', { className: 'obc-tablewrap', style: { maxHeight: '75vh', overflow: 'auto' } }, h('table', { className: 'obc-table', style: { borderCollapse: 'separate', borderSpacing: 0 } },
					h('thead', null, h('tr', null, h('th', { scope: 'col', style: Object.assign({ minWidth: '220px' }, sticky, { top: 0, zIndex: 3 }) }, __('Vaardigheid', 'online-basketball-coach')), cats.map((c) => h('th', { key: c.id, scope: 'col', style: { textAlign: 'center', whiteSpace: 'nowrap', position: 'sticky', top: 0, background: '#fff', zIndex: 2 } }, c.name)))),
					h('tbody', null, rows.map((r) => h('tr', { key: r.key },
						h('th', { scope: 'row', style: Object.assign({ fontWeight: 600 }, sticky) },
							h('span', { style: { display: 'inline-flex', alignItems: 'center', gap: '8px' } },
								h('span', { 'aria-hidden': 'true', style: { width: '9px', height: '9px', borderRadius: '50%', background: r.type ? r.type.color : 'var(--obc-line-2)', flex: 'none' } }),
								r.o && onOpen ? h('button', { type: 'button', className: 'obc-linkbtn', style: { fontWeight: 600, color: 'var(--obc-ink)', textAlign: 'left' }, onClick: () => onOpen(r.o.id) }, r.title) : r.title, r.type && h('span', { className: 'obc-muted obc-small', style: { fontWeight: 400 } }, r.type.name))),
						cats.map((c) => {
							const st = state(r, c);
							return h('td', { key: c.id, style: { textAlign: 'center', padding: '2px' } }, edit && r.lid
								? h('button', { type: 'button', title: hint(r, c, st), 'aria-label': hint(r, c, st), 'aria-pressed': !!st, disabled: busy === r.key + '-' + c.id, onClick: () => toggle(r, c, st), style: { width: '100%', minWidth: '44px', height: '34px', border: 0, borderRadius: '6px', background: st ? 'var(--obc-accent-soft)' : 'transparent', cursor: 'pointer', font: 'inherit' } }, mark(r, st))
								: h('span', { title: st === 'start' ? __('Begint hier', 'online-basketball-coach') : st === 'repeat' ? __('Herhaling', 'online-basketball-coach') : undefined }, mark(r, st)));
						})))))));
	}

	/** Search, skill category and tag filter of a skill list. */
	function useSkillFilter(filter) {
		const [q, setQ] = useState('');
		const [type, setType] = useState(filter && filter.type ? String(filter.type) : '');
		const [tag, setTag] = useState(filter && filter.tag ? filter.tag : '');
		const term = q.trim().toLowerCase();
		const match = (x) => (!type || (type === 'none' ? !x.type : x.type && String(x.type.id) === type)) && (!tag || x.tags.indexOf(tag) >= 0) && (!term || (x.title + ' ' + x.tags.join(' ') + ' ' + exPlain(x.description) + ' ' + x.points.join(' ')).toLowerCase().indexOf(term) >= 0);
		const bar = (types, extra) => h('div', { style: { display: 'flex', gap: '8px', flexWrap: 'wrap', alignItems: 'center' } },
			h('input', { className: 'obc-input', type: 'search', value: q, onChange: (e) => setQ(e.target.value), placeholder: __('Zoek op naam, tag, beschrijving of leerpunt', 'online-basketball-coach'), 'aria-label': __('Zoeken', 'online-basketball-coach'), style: { maxWidth: '300px' } }),
			h('select', { className: 'obc-input', value: type, onChange: (e) => setType(e.target.value), 'aria-label': __('Vaardigheidscategorie', 'online-basketball-coach'), style: { maxWidth: '220px' } }, h('option', { value: '' }, __('Alle categorieën', 'online-basketball-coach')), types.map((t) => h('option', { key: t.id, value: t.id }, t.name)), h('option', { value: 'none' }, __('Zonder categorie', 'online-basketball-coach'))),
			tag && h('span', { style: { display: 'inline-flex', alignItems: 'center', gap: '4px', background: 'var(--obc-accent-soft)', color: 'var(--obc-accent-text)', borderRadius: '999px', padding: '3px 4px 3px 10px', fontWeight: 600, fontSize: '13px' } }, '#' + tag, h('button', { type: 'button', className: 'obc-iconbtn', 'aria-label': __('Tagfilter verwijderen', 'online-basketball-coach'), onClick: () => setTag(''), style: { width: '22px', height: '22px' } }, '×')),
			extra);
		const tagLinks = (x) => x.tags.length > 0 && h('span', { style: { display: 'inline-flex', gap: '6px', flexWrap: 'wrap' } }, x.tags.map((t) => h('button', { key: t, type: 'button', className: 'obc-linkbtn obc-small', style: { color: 'var(--obc-muted)', fontWeight: 500 }, onClick: () => setTag(t) }, '#' + t)));
		return { match, bar, tagLinks, setTag, setType, any: !!(term || type || tag) };
	}
	/** Where a library skill comes from. A copy of the central bank shows the bank plus its origin there. */
	const SKILL_SOURCE = { masterplan: __('Masterplan', 'online-basketball-coach'), bank: __('Vaardighedenbank', 'online-basketball-coach'), own: __('Eigen', 'online-basketball-coach'), import: __('Import', 'online-basketball-coach') };
	// Masterplan and Vaardighedenbank say where a skill comes from; Centrale bank only for what the site administrator added himself.
	const skillSourceText = (x) => (x.source && x.source !== 'own' ? SKILL_SOURCE[x.source] || SKILL_SOURCE.own : x.central ? __('Centrale bank', 'online-basketball-coach') : SKILL_SOURCE.own);
	const skillSourceKeys = (x) => (x.central ? ['central'].concat(x.source && x.source !== 'own' ? [x.source] : []) : [x.source || 'own']);
	const skillSourceBadge = (x) => h('span', { title: __('Bron van deze vaardigheid', 'online-basketball-coach'), style: { fontSize: '11px', fontWeight: 600, color: x.central ? '#015c8c' : 'var(--obc-ink-2)', background: x.central ? '#e1f0f8' : 'var(--obc-tint)', borderRadius: '999px', padding: '1px 8px', whiteSpace: 'nowrap' } }, skillSourceText(x));
	const typePill = (t) => (t ? h('span', { style: { fontSize: '11px', fontWeight: 700, color: '#fff', background: t.color, borderRadius: '999px', padding: '1px 8px', whiteSpace: 'nowrap' } }, t.name) : h('span', { className: 'obc-muted' }, '—'));

	/** Skills of one plan version as a list (for trainers): search, filter on category or tag, open a skill. */
	function PlanSkillList({ ctx, id, filter }) {
		const [s] = useLoad(() => api(ctx.base + '/plan/' + id), [id]);
		const [open, setOpen] = useState(null);
		const flt = useSkillFilter(filter);
		if (s.error) return h(ErrorNote, { error: s.error });
		if (!s.data) return h(Loading);
		const p = s.data.plan;
		const rank = (cid) => p.categories.findIndex((c) => c.id === cid);
		const all = p.skills.filter((x) => !x.repeats_of).sort((a, b) => rank(a.category_id) - rank(b.category_id) || collator.compare(a.title, b.title));
		const rows = all.filter(flt.match);
		const sel = open ? p.skills.find((x) => x.id === open) : null;
		return h('div', { className: 'obc-stack' },
			h('p', { className: 'obc-hint' }, sprintf(__('De vaardigheden uit %s, van jong naar oud. Klik op een tag of categorie om te filteren.', 'online-basketball-coach'), p.title)),
			flt.bar(p.types),
			h(Card, { pad: false }, h(Table, {
				rowKey: (r) => r.id, rows, empty: all.length ? __('Geen vaardigheden met dit filter.', 'online-basketball-coach') : __('Dit plan heeft nog geen vaardigheden.', 'online-basketball-coach'),
				columns: [
					{ key: 'title', label: __('Vaardigheid', 'online-basketball-coach'), render: (r) => h('div', { style: { display: 'flex', flexDirection: 'column', gap: '2px' } }, h('button', { type: 'button', className: 'obc-linkbtn', style: { fontWeight: 700, textAlign: 'left' }, onClick: () => setOpen(r.id) }, r.title), flt.tagLinks(r)) },
					{ key: 'type', label: __('Categorie', 'online-basketball-coach'), render: (r) => (r.type ? h('button', { type: 'button', onClick: () => flt.setType(String(r.type.id)), style: { border: 0, padding: 0, background: 'none', cursor: 'pointer' }, title: sprintf(__('Alle vaardigheden in %s', 'online-basketball-coach'), r.type.name) }, typePill(r.type)) : typePill(null)) },
					{ key: 'age', label: __('Leeftijd', 'online-basketball-coach'), render: (r) => h('span', { className: 'obc-small' }, skillPlace(p, r)) },
					{ key: 'media', label: '', render: (r) => h('span', { className: 'obc-muted obc-small', style: { whiteSpace: 'nowrap' } }, [r.points.length && plural(r.points.length, __('%d leerpunt', 'online-basketball-coach'), __('%d leerpunten', 'online-basketball-coach')), mediaCount(r.media)].filter(Boolean).join(' · ')) },
				],
			})),
			sel && h(SkillView, { key: sel.id, extra: h(SkillExercises, { ctx, skillId: (sel.repeats_of ? (p.skills.find((x) => x.id === sel.repeats_of) || sel) : sel).skill_id }), item: sel, place: skillPlace(p, sel), onClose: () => setOpen(null), onOpen: (rid) => setOpen(rid), onFilter: (fl) => { setOpen(null); if (fl.tag) flt.setTag(fl.tag); if (fl.type) flt.setType(String(fl.type)); } }));
	}

	/** Skill library of the club: every skill once, linked to age categories per plan version. */
	function SkillLibraryView({ ctx, filter }) {
		const [s, reload, set] = useLoad(() => api(ctx.base + '/skills'), [ctx.clubId]);
		const [open, setOpen] = useState(null);
		const [importing, setImporting] = useState(false);
		const [wxr, setWxr] = useState(false);
		const [importFile, setImportFile] = useState(null);
		const [importErr, setImportErr] = useState(null);
		const [srcF, setSrcF] = useState('');
		const fileRef = useRef(null);
		const [picked, setPicked] = useState([]);
		const [delBusy, setDelBusy] = useState(false);
		const [delErr, setDelErr] = useState(null);
		const [mineOnly] = useState(false);
		const [tplNote, setTplNote] = useState(null);
		const [preview, setPreview] = useState(null);
		const [openParts, setOpenParts] = useState({});
		const [allParts, setAllParts] = useState(false);
		const flt = useSkillFilter(filter);
		if (s.error) return h(ErrorNote, { error: s.error });
		if (!s.data) return h(Loading);
		const d = s.data;
		const tc = d.curator;
		const exists = d.items.map((x) => x.id);
		const sel = picked.filter((id) => exists.indexOf(id) >= 0);
		if (importing) return h('div', { className: 'obc-stack' },
			h('div', null, h(Btn, { size: 'sm', kind: 'ghost', onClick: () => { setImporting(false); reload(); } }, '← ' + __('Terug naar de bibliotheek', 'online-basketball-coach'))),
			h(Importer, { ctx, onDone: reload, initialFile: importFile }));
		if (wxr) return h(WxrImport, { ctx, d, initialFile: importFile, onClose: () => { setWxr(false); setImportFile(null); reload(); } });
		// One Importeren button: a WordPress export (.xml) or an Excel/csv list, recognised from the file.
		const pickImport = (f) => {
			if (fileRef.current) fileRef.current.value = '';
			if (!f) return;
			setImportErr(null);
			const ext = (f.name.split('.').pop() || '').toLowerCase();
			if (['xlsx', 'xls', 'ods', 'numbers'].indexOf(ext) >= 0) { setImportErr({ message: __('Dit is een Excel-bestand. Sla het in Excel op als CSV (UTF-8) en kies dat bestand.', 'online-basketball-coach') }); return; }
			f.slice(0, 4096).text().then((head) => {
				const isXml = ext === 'xml' || /^\s*<\?xml|<rss[\s>]|wordpress\.org\/export/i.test(head);
				setImportFile(f);
				if (isXml) setWxr(true); else setImporting(true);
			}, () => setImportErr({ message: __('Het bestand kon niet worden gelezen.', 'online-basketball-coach') }));
		};
		if (preview) return h('div', { className: 'obc-stack' },
			h('div', null, h(Btn, { size: 'sm', kind: 'ghost', onClick: () => setPreview(null) }, '← ' + __('Terug naar de bibliotheek', 'online-basketball-coach'))),
			h('div', null, h('h2', { className: 'obc-card__title', style: { margin: '0 0 4px', fontSize: '20px' } }, TPL_GROUPS[preview][0]), h('p', { className: 'obc-hint', style: { margin: 0 } }, TPL_GROUPS[preview][1])),
			h(TemplatePreview, { ctx, group: preview, extra: h(Btn, { onClick: () => setPreview(null) }, __('Annuleren', 'online-basketball-coach')), onAdded: (r, note) => { setPreview(null); set(r); setTplNote(note); } }));
		const found = d.items.filter((x) => flt.match(x) && (!mineOnly || x.mine) && (!srcF || skillSourceKeys(x).indexOf(srcF) >= 0));
		const isCentral = ctx.club.kind === 'central';
		const sources = [['central', __('Centrale bank', 'online-basketball-coach')], ].concat(CFG.nbb ? [['masterplan', __('Masterplan', 'online-basketball-coach')]] : []).concat([['bank', __('Vaardighedenbank', 'online-basketball-coach')], ['import', __('Import', 'online-basketball-coach')], ['own', __('Eigen', 'online-basketball-coach')]]).filter(([k]) => d.items.some((x) => skillSourceKeys(x).indexOf(k) >= 0));
		// Parts (a skill of onlinebasketballcoach.nl under a Masterplan technique) fold under their skill. A search or
		// filter opens every group, so a part that matches is always visible.
		const shown = {}; found.forEach((x) => { shown[x.id] = true; });
		const partsOf = {}; found.forEach((c) => { if (c.parent && shown[c.parent.id]) (partsOf[c.parent.id] = partsOf[c.parent.id] || []).push(c); });
		const isOpen = (id) => allParts || flt.any || !!openParts[id];
		const under = (r) => !!(r.parent && shown[r.parent.id]);
		const rows = [];
		found.forEach((x) => { if (under(x)) return; rows.push(x); if (isOpen(x.id)) (partsOf[x.id] || []).forEach((c) => rows.push(c)); });
		const hasParts = d.items.some((x) => x.parent);
		const lastPart = {}; Object.keys(partsOf).forEach((pid) => { const l = partsOf[pid]; lastPart[l[l.length - 1].id] = true; });
		const togglePart = (id) => setOpenParts(Object.assign({}, openParts, { [id]: !openParts[id] }));
		/** Title cell: a technique with parts gets a fold button and a preview of its parts; a part hangs on the tree line. */
		const skTitle = (r, meta) => {
			const kids = partsOf[r.id];
			const open = kids && isOpen(r.id);
			const name = h('button', { type: 'button', className: 'obc-linkbtn', style: { fontWeight: under(r) ? 500 : 700, textAlign: 'left' }, onClick: () => setOpen({ id: r.id }) }, r.title);
			const fold = kids
				? h('button', { type: 'button', className: cx('obc-skfold', open && 'is-open'), 'aria-expanded': !!open, disabled: allParts || flt.any, 'aria-label': sprintf(open ? __('Onderdelen van %s verbergen', 'online-basketball-coach') : __('Onderdelen van %s tonen', 'online-basketball-coach'), r.title), onClick: () => togglePart(r.id) }, h('span', { 'aria-hidden': 'true' }, '›'))
				: hasParts && !under(r) && h('span', { className: 'obc-skfold obc-skfold--none', 'aria-hidden': 'true' });
			const preview = kids && !open && h('button', { type: 'button', className: 'obc-skpreview', disabled: allParts || flt.any, onClick: () => togglePart(r.id) },
				h('span', { className: 'obc-skpreview__label' }, __('Onderdelen:', 'online-basketball-coach')), ' ', kids.slice(0, 3).map((c) => c.title).join(', ') + (kids.length > 3 ? sprintf(__(' en %d meer', 'online-basketball-coach'), kids.length - 3) : ''));
			return h('div', { className: cx('obc-sktitle', under(r) && 'obc-skpart') },
				fold,
				h('div', { style: { display: 'flex', flexDirection: 'column', gap: '2px', minWidth: 0 } },
					h('span', { style: { display: 'flex', alignItems: 'center', gap: '8px', flexWrap: 'wrap' } }, name, skillSourceBadge(r), kids && h('span', { className: 'obc-skcount' }, plural(kids.length, __('%d onderdeel', 'online-basketball-coach'), __('%d onderdelen', 'online-basketball-coach')))),
					r.parent && !under(r) && h('span', { className: 'obc-muted obc-small' }, sprintf(__('Onderdeel van %s', 'online-basketball-coach'), r.parent.title)),
					preview, meta));
		};
		// Skills of the central bank are kept by the site administrator: not selectable for deleting.
		const pickable = rows.filter((r) => !r.locked);
		const allOn = pickable.length > 0 && pickable.every((r) => sel.indexOf(r.id) >= 0);
		const toggle = (id) => setPicked(sel.indexOf(id) >= 0 ? sel.filter((x) => x !== id) : sel.concat([id]));
		const toggleAll = () => setPicked(allOn ? sel.filter((id) => !pickable.some((r) => r.id === id)) : sel.concat(pickable.map((r) => r.id).filter((id) => sel.indexOf(id) < 0)));
		const removeSel = () => {
			if (!window.confirm(sprintf(sel.length === 1 ? __('%d vaardigheid uit de bibliotheek en uit concepten verwijderen? Een vastgesteld plan houdt haar.', 'online-basketball-coach') : __('%d vaardigheden uit de bibliotheek en uit concepten verwijderen? Een vastgesteld plan houdt ze.', 'online-basketball-coach'), sel.length))) return;
			setDelBusy(true); setDelErr(null);
			api(ctx.base + '/skills/delete', { method: 'POST', data: { ids: sel } }).then((r) => { setDelBusy(false); setPicked([]); set(r); }, (e) => { setDelBusy(false); setDelErr(e); });
		};
		const place = (p) => (p ? [p.start].concat(p.repeats.map((r) => '↻ ' + r)).join(' · ') : '—');
		const placeText = (x) => [x.draft && sprintf(__('Concept: %s', 'online-basketball-coach'), place(x.draft)), x.current && sprintf(__('Vastgesteld: %s', 'online-basketball-coach'), place(x.current))].filter(Boolean).join('  ·  ') || __('Nog in geen plan', 'online-basketball-coach');
		const cur = open && open.id ? d.items.find((x) => x.id === open.id) : null;
		return h('div', { className: 'obc-stack' },
			h('p', { className: 'obc-hint' }, tc ? __('Elke vaardigheid staat één keer in de bibliotheek. In het plan koppel je haar aan leeftijdscategorieën, per vaardigheid of in de matrix. Een wijziging hier geldt voor elk concept; een vastgesteld plan verandert niet.', 'online-basketball-coach') : __('Je vaardighedenbibliotheek. Een vaardigheid staat er één keer in; in het opleidingsplan zet je haar in een leeftijdscategorie en herhaal je haar in latere categorieën.', 'online-basketball-coach')),
			flt.bar(d.types, h(Fragment, null,
				sources.length > 1 && h('select', { className: 'obc-input', value: srcF, onChange: (e) => setSrcF(e.target.value), 'aria-label': __('Bron', 'online-basketball-coach'), style: { maxWidth: '200px' } }, h('option', { value: '' }, __('Alle bronnen', 'online-basketball-coach')), sources.map(([k, l]) => h('option', { key: k, value: k }, l))),
				hasParts && h(Check, { label: __('Alle onderdelen tonen', 'online-basketball-coach'), checked: allParts, onChange: setAllParts }),
				h('span', { style: { flex: 1 } }),
				tc && isCentral && CFG.nbb && h(Btn, { title: TPL_GROUPS.techniek[1], onClick: () => setPreview('techniek') }, __('Masterplan-technieken toevoegen', 'online-basketball-coach')),
				tc && isCentral && h(Btn, { title: TPL_GROUPS.obc[1], onClick: () => setPreview('obc') }, __('Vaardighedenbank toevoegen', 'online-basketball-coach')),
				tc && !isCentral && h(Btn, { title: TPL_GROUPS.central[1], onClick: () => setPreview('central') }, __('Uit de centrale bank', 'online-basketball-coach')),
				tc && h('label', { className: 'obc-btn obc-btn--secondary', title: __('Een lijst uit Excel (opgeslagen als csv) of een WordPress-export (.xml): de app herkent het bestand zelf.', 'online-basketball-coach') }, __('Importeren', 'online-basketball-coach'), h('input', { ref: fileRef, type: 'file', accept: '.csv,.txt,.xml,text/csv,text/xml,.xlsx,.xls', style: { display: 'none' }, onChange: (e) => pickImport(e.target.files[0]) })),
				h(Btn, { kind: 'primary', onClick: () => setOpen({ edit: true }) }, __('+ Vaardigheid', 'online-basketball-coach')))),
			h(ErrorNote, { error: importErr, onClose: () => setImportErr(null) }),
			h(ErrorNote, { error: delErr, onClose: () => setDelErr(null) }),
			tplNote && h(Alert, { tone: 'ok', onClose: () => setTplNote(null) }, tplNote),
			sel.length > 0 && h('div', { role: 'region', 'aria-label': __('Selectie', 'online-basketball-coach'), style: { display: 'flex', gap: '10px', alignItems: 'center', flexWrap: 'wrap', padding: '10px 14px', background: 'var(--obc-accent-soft)', borderRadius: '10px' } },
				h('strong', null, plural(sel.length, __('%d vaardigheid geselecteerd', 'online-basketball-coach'), __('%d vaardigheden geselecteerd', 'online-basketball-coach'))),
				h('span', { style: { flex: 1 } }),
				h(Btn, { size: 'sm', kind: 'ghost', disabled: delBusy, onClick: () => setPicked([]) }, __('Selectie wissen', 'online-basketball-coach')),
				h(Btn, { size: 'sm', kind: 'danger', disabled: delBusy, onClick: removeSel }, delBusy ? __('Bezig…', 'online-basketball-coach') : __('Verwijderen', 'online-basketball-coach'))),
			h(Card, { pad: false }, h(Table, {
				rowKey: (r) => r.id, rows, rowClass: (r) => (under(r) ? cx('obc-skrow--part', lastPart[r.id] && 'is-last') : partsOf[r.id] && isOpen(r.id) ? 'obc-skrow--open' : ''), empty: d.items.length ? __('Geen vaardigheden gevonden.', 'online-basketball-coach') : __('De bibliotheek is nog leeg. Voeg een vaardigheid toe of importeer een lijst uit Excel.', 'online-basketball-coach'),
				columns: [
					tc && d.items.some((x) => !x.locked) && { key: 'pick', label: h('input', { type: 'checkbox', checked: allOn, disabled: !pickable.length, onChange: toggleAll, 'aria-label': flt.any ? __('Alle gefilterde vaardigheden selecteren', 'online-basketball-coach') : __('Alle vaardigheden selecteren', 'online-basketball-coach'), style: { width: '18px', height: '18px', margin: 0 } }), render: (r) => r.locked ? null : h('input', { type: 'checkbox', checked: sel.indexOf(r.id) >= 0, onChange: () => toggle(r.id), 'aria-label': sprintf(__('%s selecteren', 'online-basketball-coach'), r.title), style: { width: '18px', height: '18px', margin: 0 } }) },
					{ key: 'title', label: __('Vaardigheid', 'online-basketball-coach'), render: (r) => skTitle(r, (r.tags.length > 0 || r.media.length > 0 || r.points.length > 0 || r.related.length > 0) && h('span', { style: { display: 'flex', gap: '8px', flexWrap: 'wrap', alignItems: 'center' } }, flt.tagLinks(r), h('span', { className: 'obc-muted obc-small' }, [r.points.length && plural(r.points.length, __('%d leerpunt', 'online-basketball-coach'), __('%d leerpunten', 'online-basketball-coach')), mediaCount(r.media), r.related.length && plural(r.related.length, __('%d gerelateerd', 'online-basketball-coach'), __('%d gerelateerd', 'online-basketball-coach'))].filter(Boolean).join(' · ')))) },
					{ key: 'type', label: __('Categorie', 'online-basketball-coach'), render: (r) => (r.type ? h('button', { type: 'button', onClick: () => flt.setType(String(r.type.id)), style: { border: 0, padding: 0, background: 'none', cursor: 'pointer' }, title: sprintf(__('Alle vaardigheden in %s', 'online-basketball-coach'), r.type.name) }, typePill(r.type)) : typePill(null)) },
					{ key: 'draft', label: __('In het concept', 'online-basketball-coach'), render: (r) => h('span', { className: 'obc-small' }, d.draft ? place(r.draft) : '—') },
					{ key: 'current', label: __('Vastgesteld plan', 'online-basketball-coach'), render: (r) => h('span', { className: 'obc-small obc-muted' }, d.current ? place(r.current) : '—') },
				].filter(Boolean),
			})),
			open && cur && !open.edit && h(SkillView, { key: 'v' + cur.id, extra: h(SkillExercises, { ctx, skillId: cur.id }), item: cur, place: placeText(cur), onClose: () => setOpen(null), onEdit: cur.can_edit ? () => setOpen({ id: cur.id, edit: true }) : null, onOpen: (rid) => setOpen({ id: rid }), onFilter: (fl) => { setOpen(null); if (fl.tag) flt.setTag(fl.tag); if (fl.type) flt.setType(String(fl.type)); } }),
			open && open.edit && (!open.id || cur) && h(LibraryEditor, { key: 'e' + (open.id || 'new'), ctx, d, item: cur, onClose: () => setOpen(cur ? { id: cur.id } : null), onSaved: (r, id) => { set(r); setOpen(id ? { id } : null); } }));
	}

	/* ---------- WordPress export (WXR) → skill rows; parsed in the browser, imported through import/skills ---------- */

	const wxrNorm = (v) => String(v || '').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/[^a-z0-9]/g, '').replace(/([a-z])0+(\d)/g, '$1$2');
	const phpStrings = (v) => { const out = []; const re = /s:\d+:"([^"]*)";/g; let m; while ((m = re.exec(v || ''))) out.push(m[1]); return out.length || !v ? out : [String(v)]; };

	/** WordPress HTML (with page builder shortcodes) to plain text: paragraphs, numbered and bulleted lists, tab titles as headings. */
	function wpText(html) {
		const src = String(html || '').replace(/\[vc_tta_section[^\]]*?title="([^"]*)"[^\]]*\]/g, '<h4>$1</h4>').replace(/\[\/?[a-z][a-z0-9_]*(?:\s[^\]]*)?\]/gi, '').replace(/\r\n?/g, '\n').replace(/(<\/?(?:ul|ol|li|p|div|h\d|table|tr|td|blockquote)(?:\s[^>]*)?>)\s*\n\s*/gi, '$1').replace(/\s*\n\s*(?=<\/?(?:ul|ol|li|p|div|h\d|table|tr|td|blockquote)[\s>])/gi, '').replace(/\n{2,}/g, '<p></p>').replace(/\n/g, '<br>');
		const doc = new DOMParser().parseFromString('<div>' + src + '</div>', 'text/html');
		let out = '';
		const walk = (n, ol) => {
			if (n.nodeType === 3) { out += n.textContent.replace(/[ \t\u00a0]+/g, ' '); return; }
			if (n.nodeType !== 1) return;
			const t = n.tagName.toLowerCase();
			if (t === 'script' || t === 'style' || t === 'iframe') return;
			if (t === 'br') { out += '\n'; return; }
			if (t === 'li') { out += '\n' + (ol ? ol.n++ + '. ' : '• '); n.childNodes.forEach((c) => walk(c, null)); return; }
			const block = /^(p|div|h[1-6]|ul|ol|table|tr|blockquote)$/.test(t);
			if (block) out += '\n\n';
			const counter = t === 'ol' ? { n: 1 } : null;
			n.childNodes.forEach((c) => walk(c, counter || (t === 'ul' ? null : ol)));
			if (block) out += '\n\n';
		};
		walk(doc.body.firstChild, null);
		return out.split('\n').map((l) => l.trim()).join('\n').replace(/\n{3,}/g, '\n\n').replace(/\n(\d+\.|•) *\n/g, '\n$1 ').trim();
	}

	/** Learning points from an HTML list; a bold line or paragraph above a list becomes the prefix ("Passen: duimen achter de bal"). */
	function wpPoints(html) {
		if (!String(html || '').trim()) return [];
		const doc = new DOMParser().parseFromString('<div>' + html + '</div>', 'text/html');
		const out = []; let head = '';
		const walk = (n) => {
			if (n.nodeType !== 1) return;
			const t = n.tagName.toLowerCase();
			if (t === 'li') { const x = n.textContent.replace(/\s+/g, ' ').trim(); if (x) out.push(head ? head + ': ' + x : x); return; }
			if (/^(p|h[1-6]|strong|b)$/.test(t) && !n.querySelector('li')) { const x = n.textContent.replace(/\s+/g, ' ').replace(/:$/, '').trim(); if (x) head = x; return; }
			n.childNodes.forEach(walk);
		};
		walk(doc.body.firstChild);
		return out.length ? out : wpText(html).split('\n').map((l) => l.replace(/^(\d+\.|•)\s*/, '').trim()).filter(Boolean);
	}

	function parseWxr(text) {
		const doc = new DOMParser().parseFromString(text, 'text/xml');
		if (doc.getElementsByTagName('parsererror').length || !doc.getElementsByTagName('channel').length) throw { message: __('Dit is geen geldige WordPress-export (.xml).', 'online-basketball-coach') };
		const val = (el, tag) => { const n = el.getElementsByTagName(tag)[0]; return n ? n.textContent : ''; };
		const items = Array.from(doc.getElementsByTagName('item'));
		const files = {}; const types = {}; const catTerms = {};
		items.forEach((it) => { const pt = val(it, 'wp:post_type'); if (pt === 'attachment') files[val(it, 'wp:post_id')] = val(it, 'wp:attachment_url'); else if (!/^(nav_menu_item|revision|wp_|custom_css|oembed_cache)/.test(pt)) types[pt] = (types[pt] || 0) + 1; });
		const list = (pt) => items.filter((it) => val(it, 'wp:post_type') === pt && !/^(trash|auto-draft)$/.test(val(it, 'wp:status'))).map((it, n) => {
			const meta = {};
			Array.from(it.getElementsByTagName('wp:postmeta')).forEach((m) => { meta[val(m, 'wp:meta_key')] = val(m, 'wp:meta_value'); });
			const terms = []; const ages = [];
			Array.from(it.getElementsByTagName('category')).forEach((c) => { const dom = c.getAttribute('domain') || ''; const name = c.textContent.replace(/&amp;/g, '&').trim(); if (!name) return; if (/leeftijd|age/i.test(dom) || /^u\s?\d{1,2}$/i.test(name)) ages.push(name); else { terms.push(name); if (/categor/i.test(dom)) catTerms[name] = true; } });
			const content = val(it, 'content:encoded');
			const imgIds = [meta._thumbnail_id].concat(String(meta.images || '').match(/\d+/g) || []).concat((content.match(/\[us_image[^\]]*image="(\d+)"/g) || []).map((x) => /image="(\d+)"/.exec(x)[1])).filter(Boolean);
			const videos = phpStrings(meta.videos).concat((content.match(/\[vc_video[^\]]*link="([^"]+)"/g) || []).map((x) => /link="([^"]+)"/.exec(x)[1])).concat(content.match(/https:\/\/(?:www\.)?(?:youtube\.com\/watch\?v=|youtu\.be\/|vimeo\.com\/)[A-Za-z0-9_?=&-]+/g) || []).map((u) => u.trim()).filter((u, i, a) => /^https:\/\//.test(u) && a.indexOf(u) === i);
			let description = wpText(content);
			if (!description) description = wpText(val(it, 'excerpt:encoded'));
			return { line: n + 1, title: val(it, 'title').trim(), description, points: wpPoints(meta.leerpunten || meta['wpcf-vaardigheden_leerpunten'] || ''), videos, images: imgIds.map((id) => files[id]).filter((u, i, a) => u && a.indexOf(u) === i), terms: terms.filter((x, i, a) => a.indexOf(x) === i), ages: ages.filter((x, i, a) => a.indexOf(x) === i) };
		}).filter((x) => x.title);
		const main = Object.keys(types).sort((a, b) => types[b] - types[a])[0];
		const ch = doc.getElementsByTagName('channel')[0];
		const rows = main ? list(main) : [];
		return { site: val(ch, 'title'), types, main, list: rows, catTerms };
	}

	/** Import of skills from a WordPress export: map terms to categories or tags, age terms to age categories, check, import, then fetch the images. */
	function WxrImport({ ctx, d, onClose, initialFile }) {
		const [src, setSrc] = useState(null);
		const [pt, setPt] = useState('');
		const [termMap, setTermMap] = useState({});
		const [ageMap, setAgeMap] = useState({});
		const [opt, setOpt] = useState({ update: true, link: true, images: true });
		const [check, setCheck] = useState(null);
		const [done, setDone] = useState(null);
		const [prog, setProg] = useState(null);
		const [busy, setBusy] = useState(false);
		const [err, setErr] = useState(null);
		const read = (file) => {
			if (!file) return;
			setErr(null); setCheck(null);
			file.text().then((t) => {
				const p = parseWxr(t);
				if (!p.main) throw { message: __('Er staan geen berichten in deze export.', 'online-basketball-coach') };
				const typeNames = d.types.map((x) => wxrNorm(x.name));
				// Terms that are age groups (X12, U14, M16, Peanuts…) or match a club category count as ages, whatever their taxonomy.
				const ageRe = /^(peanuts?|[xmvuo]\s?\d{1,2}|[jm]o\s?\d{1,2}|senioren|recreanten)$/i;
				const catNames = d.categories.map((c) => wxrNorm(c.name));
				p.list.forEach((x) => { const move = x.terms.filter((n) => ageRe.test(n.trim()) || catNames.indexOf(wxrNorm(n)) >= 0); if (move.length) { x.terms = x.terms.filter((n) => move.indexOf(n) < 0); x.ages = x.ages.concat(move.filter((n) => x.ages.indexOf(n) < 0)); } });
				const num = (v) => (/(\d{1,2})/.exec(v) || [])[1];
				const findCat = (n) => { const k = wxrNorm(n); const c = d.categories.find((cc) => wxrNorm(cc.name) === k) || (num(n) && d.categories.find((cc) => num(cc.name) === num(n))) || (/peanut/i.test(n) && d.categories.find((cc) => /peanut/i.test(cc.name))); return c ? c.id : 0; };
				const tm = {}; const am = {};
				p.list.forEach((x) => { x.terms.forEach((n) => { if (!(n in tm)) tm[n] = typeNames.indexOf(wxrNorm(n)) >= 0 || p.catTerms[n] ? 'type' : 'tag'; }); x.ages.forEach((n) => { if (!(n in am)) am[n] = findCat(n); }); });
				setSrc(p); setPt(p.main); setTermMap(tm); setAgeMap(am);
			}).catch((e) => setErr(e && e.message ? e : { message: __('Het bestand kon niet worden gelezen.', 'online-basketball-coach') }));
		};
		useEffect(() => { if (initialFile) read(initialFile); }, [initialFile]);
		const all = src ? parseWxrList(src, pt) : [];
		function parseWxrList(p, type) { return type === p.main ? p.list : []; }
		const count = (key) => { const c = {}; all.forEach((x) => x[key].forEach((n) => { c[n] = (c[n] || 0) + 1; })); return Object.keys(c).sort((a, b) => c[b] - c[a] || collator.compare(a, b)).map((n) => ({ name: n, count: c[n] })); };
		const terms = count('terms');
		const ages = count('ages');
		const rank = (id) => d.categories.findIndex((c) => c.id === id);
		const rows = () => all.map((x) => {
			const typ = x.terms.filter((n) => termMap[n] === 'type').sort((a, b) => terms.findIndex((t) => t.name === a) - terms.findIndex((t) => t.name === b));
			const cats = x.ages.map((n) => +ageMap[n] || 0).filter(Boolean).filter((v, i, a) => a.indexOf(v) === i).sort((a, b) => rank(a) - rank(b));
			const name = (id) => (d.categories.find((c) => c.id === id) || {}).name;
			return Object.assign({ _line: x.line, title: x.title, type: typ[0] || '', tags: x.terms.filter((n) => termMap[n] === 'tag' || (termMap[n] === 'type' && n !== typ[0])), description: x.description, points: x.points, video_url: x.videos }, opt.link && cats.length ? { start: name(cats[0]), repeat: cats.slice(1).map(name).join(';') } : {}, opt.images ? { images: x.images } : {});
		});
		const primary = all.map((x) => x.terms.filter((n) => termMap[n] === 'type').sort((a, b) => terms.findIndex((t) => t.name === a) - terms.findIndex((t) => t.name === b))[0]).filter(Boolean);
		const known = d.types.map((t) => wxrNorm(t.name));
		const newCats = primary.filter((n, i, a) => a.indexOf(n) === i && known.indexOf(wxrNorm(n)) < 0);
		const setAll = (v) => { const m2 = {}; terms.forEach((t) => { m2[t.name] = v; }); setTermMap(m2); setCheck(null); };
		const send = (dry) => api(ctx.base + '/import/skills', { method: 'POST', data: { rows: rows(), dry_run: dry, update_existing: opt.update, plan_id: opt.link && d.draft ? d.draft.id : null, create_draft: opt.link && !d.draft } });
		const run = (dry) => { setBusy(true); setErr(null); send(dry).then((r) => { setBusy(false); if (dry) setCheck(r); else { setDone(r); fetchImages(r.image_jobs || []); } }, (e) => { setBusy(false); setErr(e); }); };
		const fetchImages = (jobs) => {
			const tasks = []; jobs.forEach((j) => j.urls.forEach((u) => tasks.push([j, u])));
			if (!tasks.length) return;
			const state = { n: 0, total: tasks.length, ok: 0, same: 0, failed: [] };
			setProg(Object.assign({}, state));
			tasks.reduce((p, [j, u]) => p.then(() => docReq(ctx, '/skills/' + j.skill_id + '/media', 'POST', { remote_url: u }).then(() => { state.ok++; }, (e) => { if (e && e.code === 'media_exists') state.same++; else state.failed.push(j.title + ': ' + ((e && e.message) || u)); }).then(() => { state.n++; setProg(Object.assign({}, state)); })), Promise.resolve());
		};
		const seg = (value, onChange, opts) => h('div', { className: 'obc-seg', role: 'radiogroup' }, opts.map(([k, l]) => h('button', { key: k, type: 'button', role: 'radio', 'aria-checked': value === k, className: cx('obc-seg__btn', value === k && 'is-active'), onClick: () => onChange(k) }, l)));
		const summary = (r) => h('div', { style: { display: 'flex', gap: '8px', flexWrap: 'wrap' } }, Object.keys(IMPORT_ACTION).filter((k) => r.summary[k]).map((k) => h(Badge, { key: k, tone: IMPORT_ACTION[k][1] }, IMPORT_ACTION[k][0] + ': ' + r.summary[k])));
		const back = h('div', null, h(Btn, { size: 'sm', kind: 'ghost', onClick: onClose }, '← ' + __('Terug naar de bibliotheek', 'online-basketball-coach')));
		if (done) {
			const running = prog && prog.n < prog.total;
			return h('div', { className: 'obc-stack' }, back,
				h(Card, { title: __('Import uit WordPress', 'online-basketball-coach') },
					summary(done),
					done.notes.map((n, i) => h('p', { key: i, className: 'obc-hint' }, n)),
					prog && h('div', { style: { display: 'flex', flexDirection: 'column', gap: '6px', marginTop: '12px' } },
						h('strong', null, running ? sprintf(__('Afbeeldingen ophalen: %1$d van %2$d', 'online-basketball-coach'), prog.n, prog.total) : sprintf(__('Afbeeldingen: %1$d opgehaald, %2$d stonden er al, %3$d mislukt.', 'online-basketball-coach'), prog.ok, prog.same, prog.failed.length)),
						h('div', { style: { height: '8px', background: 'var(--obc-tint)', borderRadius: '99px', overflow: 'hidden' } }, h('div', { style: { width: Math.round((prog.n / prog.total) * 100) + '%', height: '100%', background: 'var(--obc-accent)', transition: 'width .2s' } })),
						running && h('span', { className: 'obc-muted obc-small' }, __('Laat dit scherm open tot alle afbeeldingen binnen zijn.', 'online-basketball-coach')),
						prog.failed.length > 0 && h('details', null, h('summary', null, __('Mislukte afbeeldingen', 'online-basketball-coach')), h('ul', { className: 'obc-small' }, prog.failed.map((f, i) => h('li', { key: i }, f))))),
					h('div', { className: 'obc-actions', style: { marginTop: '14px' } }, h(Btn, { kind: 'primary', disabled: running, onClick: onClose }, __('Naar de bibliotheek', 'online-basketball-coach')))));
		}
		return h('div', { className: 'obc-stack' }, back,
			h(Card, { title: __('Importeren uit WordPress', 'online-basketball-coach') },
				h(ErrorNote, { error: err, onClose: () => setErr(null) }),
				h('p', { className: 'obc-hint' }, __('Maak in WordPress een export via Gereedschap → Exporteren, met alleen het berichttype van de vaardigheden. Kies hier het .xml-bestand. Er verandert nog niets tot je op Importeren klikt.', 'online-basketball-coach')),
				h('input', { type: 'file', accept: '.xml,text/xml', onChange: (e) => read(e.target.files[0]), 'aria-label': __('WordPress-export', 'online-basketball-coach') }),
				src && h('p', { className: 'obc-small', style: { marginTop: '10px' } }, sprintf(__('%1$s · %2$d vaardigheden · %3$d met afbeeldingen · %4$d met video’s', 'online-basketball-coach'), src.site, all.length, all.filter((x) => x.images.length).length, all.filter((x) => x.videos.length).length))),
			src && terms.length > 0 && h(Card, { title: __('Termen', 'online-basketball-coach') },
				h('p', { className: 'obc-hint' }, __('Termen uit de vaardigheidscategorieën van WordPress staan op Categorie. Een vaardigheid heeft één categorie: bij meer telt de term die het vaakst voorkomt, de andere worden tags. Categorieën die nog niet bestaan, worden aangemaakt.', 'online-basketball-coach')),
				h('div', { style: { display: 'flex', gap: '8px', flexWrap: 'wrap', alignItems: 'center', marginBottom: '10px' } },
					h(Btn, { size: 'sm', onClick: () => setAll('type') }, __('Alles categorie', 'online-basketball-coach')), h(Btn, { size: 'sm', onClick: () => setAll('tag') }, __('Alles tag', 'online-basketball-coach')),
					h('span', { className: 'obc-small', style: { flex: 1, minWidth: '220px' } }, newCats.length ? sprintf(__('Nieuwe vaardigheidscategorieën (%1$d): %2$s', 'online-basketball-coach'), newCats.length, newCats.join(', ')) : __('Er worden geen nieuwe vaardigheidscategorieën aangemaakt.', 'online-basketball-coach'))),
				h('div', { style: { display: 'grid', gridTemplateColumns: 'repeat(auto-fill, minmax(300px, 1fr))', gap: '8px 20px' } }, terms.map((t) => h('div', { key: t.name, style: { display: 'flex', alignItems: 'center', justifyContent: 'space-between', gap: '10px', padding: '4px 0', borderBottom: '1px solid var(--obc-line)' } },
					h('span', null, h('strong', null, t.name), h('span', { className: 'obc-muted obc-small' }, ' · ' + t.count)),
					seg(termMap[t.name], (v) => { setTermMap(Object.assign({}, termMap, { [t.name]: v })); setCheck(null); }, [['type', __('Categorie', 'online-basketball-coach')], ['tag', __('Tag', 'online-basketball-coach')], ['skip', __('Negeren', 'online-basketball-coach')]]))))),
			src && ages.length > 0 && h(Card, { title: __('Leeftijdscategorieën', 'online-basketball-coach') },
				h('p', { className: 'obc-hint' }, !d.categories.length ? __('Er zijn nog geen leeftijdscategorieën. Voeg ze toe onder Instellingen → Leeftijdscategorieën en kies het bestand daarna opnieuw.', 'online-basketball-coach') : d.draft ? sprintf(__('De vaardigheid begint in de jongste gekoppelde categorie en wordt in de oudere herhaald, in %s.', 'online-basketball-coach'), d.draft.title) : __('De vaardigheid begint in de jongste gekoppelde categorie en wordt in de oudere herhaald. Er is nog geen concept van het opleidingsplan; bij het importeren wordt er een gemaakt.', 'online-basketball-coach')),
				h('div', { style: { display: 'grid', gridTemplateColumns: 'repeat(auto-fill, minmax(260px, 1fr))', gap: '8px 20px' } }, ages.map((a) => h('label', { key: a.name, className: 'obc-field' }, h('span', { className: 'obc-field__label' }, a.name + ' · ' + a.count),
					h('select', { className: 'obc-input', value: ageMap[a.name] || '', onChange: (e) => { setAgeMap(Object.assign({}, ageMap, { [a.name]: +e.target.value || 0 })); setCheck(null); } }, h('option', { value: '' }, __('Niet koppelen', 'online-basketball-coach')), d.categories.map((c) => h('option', { key: c.id, value: c.id }, c.name))))))),
			src && h(Card, { title: __('Controleren en importeren', 'online-basketball-coach') },
				h('div', { style: { display: 'flex', flexDirection: 'column', gap: '6px' } },
					h(Check, { label: __('Bestaande vaardigheden met dezelfde naam bijwerken (lege velden overschrijven niets)', 'online-basketball-coach'), checked: opt.update, onChange: (v) => { setOpt(Object.assign({}, opt, { update: v })); setCheck(null); } }),
					h(Check, { label: d.draft ? sprintf(__('Leeftijdscategorieën koppelen in %s', 'online-basketball-coach'), d.draft.title) : __('Leeftijdscategorieën koppelen in een nieuw concept van het opleidingsplan', 'online-basketball-coach'), checked: opt.link, onChange: (v) => { setOpt(Object.assign({}, opt, { link: v })); setCheck(null); } }),
					h(Check, { label: sprintf(__('Afbeeldingen ophalen van %s (%d)', 'online-basketball-coach'), src.site, all.reduce((n, x) => n + x.images.length, 0)), checked: opt.images, onChange: (v) => setOpt(Object.assign({}, opt, { images: v })) })),
				check && h('div', { style: { marginTop: '14px', display: 'flex', flexDirection: 'column', gap: '10px' } },
					summary(check),
					check.notes.map((n, i) => h('p', { key: i, className: 'obc-hint', style: { margin: 0 } }, n)),
					h('div', { className: 'obc-tablewrap', style: { maxHeight: '420px', overflow: 'auto' } }, h('table', { className: 'obc-table' },
						h('thead', null, h('tr', null, [__('Vaardigheid', 'online-basketball-coach'), __('Actie', 'online-basketball-coach'), __('Leeftijd', 'online-basketball-coach'), __('Opmerkingen', 'online-basketball-coach')].map((t) => h('th', { key: t, scope: 'col' }, t)))),
						h('tbody', null, check.rows.map((r) => h('tr', { key: r.line },
							h('td', null, r.name || '—'),
							h('td', null, h(Badge, { tone: IMPORT_ACTION[r.action][1] }, IMPORT_ACTION[r.action][0]), r.changes.length > 0 && h('span', { className: 'obc-muted obc-small' }, ' ' + r.changes.map((k) => IMPORT_FIELD_LABEL[k] || k).join(', '))),
							h('td', { className: 'obc-small' }, r.links.join(' · ')),
							h('td', { className: 'obc-small' }, [r.message].concat(r.warnings).filter(Boolean).join(' ')))))))),
				h('div', { className: 'obc-actions', style: { marginTop: '14px' } },
					h(Btn, { disabled: busy || !all.length, onClick: () => run(true) }, busy && !check ? __('Bezig…', 'online-basketball-coach') : __('Controleren', 'online-basketball-coach')),
					h(Btn, { kind: 'primary', disabled: busy || !check, onClick: () => run(false) }, busy && check ? __('Bezig…', 'online-basketball-coach') : sprintf(__('Importeren (%d)', 'online-basketball-coach'), check ? check.summary.create + check.summary.update + check.summary.unchanged : 0)),
					h(Btn, { kind: 'ghost', onClick: onClose }, __('Annuleren', 'online-basketball-coach')))));
	}

	function LibraryEditor({ ctx, d, item, onSaved, onClose }) {
		const [f, bind, setF] = useForm(item ? { title: item.title, type_id: item.type ? item.type.id : '', tags: item.tags.join(', '), description: item.description, points: item.points.join('\n'), related: item.related.map((r) => r.id), shared: item.shared, parent_id: item.parent ? item.parent.id : '' } : { title: '', type_id: d.types[0] ? d.types[0].id : '', tags: '', description: '', points: '', related: [], shared: true, parent_id: '' });
		const hasKids = item && item.children && item.children.length > 0;
		const parentOpts = d.items.filter((x) => !x.parent && (!item || x.id !== item.id));
		const parentField = h('label', { className: 'obc-field' }, h('span', { className: 'obc-field__label' }, __('Onderdeel van', 'online-basketball-coach')),
			hasKids ? h('span', { className: 'obc-muted obc-small' }, plural(item.children.length, __('Deze vaardigheid heeft zelf %d onderdeel en kan daarom geen onderdeel zijn.', 'online-basketball-coach'), __('Deze vaardigheid heeft zelf %d onderdelen en kan daarom geen onderdeel zijn.', 'online-basketball-coach')))
				: h('select', Object.assign({ className: 'obc-input' }, bind('parent_id')), h('option', { value: '' }, __('— Geen: een vaardigheid op zichzelf', 'online-basketball-coach')), byName(parentOpts, 'title').map((o) => h('option', { key: o.id, value: o.id }, o.title))),
			!hasKids && h('span', { className: 'obc-muted obc-small' }, __('Bijvoorbeeld een vaardigheid van onlinebasketballcoach.nl onder de Masterplan-techniek waar ze bij hoort.', 'online-basketball-coach')));
		const ownsIt = !item || item.mine;
		const inPlan = item && (item.draft || item.current);
		const startPlace = item && item.draft ? { start_id: item.draft.start_id, repeat_ids: item.draft.repeat_ids } : { start_id: 0, repeat_ids: [] };
		const [pl, setPl] = useState(startPlace);
		const relOptions = d.items.filter((x) => !item || x.id !== item.id).map((x) => ({ id: x.id, title: x.title }));
		const cIdx = (cid) => d.categories.findIndex((c) => c.id === cid);
		const laterCats = pl.start_id ? d.categories.filter((c) => cIdx(c.id) > cIdx(pl.start_id)) : [];
		const [busy, setBusy] = useState(false);
		const [err, setErr] = useState(null);
		const [live, setLive] = useState(null);
		const pend = usePendingMedia();
		const [drawSk, setDrawSk] = useState(null);
		const go = (p) => { setBusy(true); setErr(null); return p.then((r) => { setBusy(false); return r; }, (e) => { setBusy(false); setErr(e); throw e; }); };
		const url = ctx.base + '/skills' + (item ? '/' + item.id : '');
		const mreq = (id, path, method, data) => docReq(ctx, '/skills/' + id + '/media' + path, method, data);
		const media = (path, method, data) => go(mreq(item.id, path, method, data)).then((r) => { setLive(r); return r; });
		const cur = live ? live.items.find((x) => x.id === item.id) || item : item;
		const placeChanged = d.curator && d.draft && JSON.stringify({ s: +pl.start_id || 0, r: pl.repeat_ids.slice().sort() }) !== JSON.stringify({ s: +startPlace.start_id || 0, r: startPlace.repeat_ids.slice().sort() });
		const save = () => go(api(url, { method: item ? 'PATCH' : 'POST', data: Object.assign({}, f, { type_id: f.type_id || null, parent_id: hasKids ? undefined : +f.parent_id || null }, ownsIt ? {} : { shared: undefined }, placeChanged ? { placement: { plan_id: d.draft.id, start_id: +pl.start_id || null, repeat_ids: pl.repeat_ids } } : {}) })).then((r) => {
			const id = r.item_id;
			if (item || !pend.list.length) return onSaved(r, id);
			let last = r;
			setBusy(true);
			return pend.upload((x) => mreq(id, '', 'POST', x).then((y) => { last = y; })).then(() => onSaved(last, id), (e) => { window.alert(__('De vaardigheid is opgeslagen, maar niet alle afbeeldingen en video’s konden worden toegevoegd.', 'online-basketball-coach') + (e && e.message ? '\n\n' + e.message : '')); onSaved(last, id); });
		}, () => {});
		const close = () => { if (live) onSaved(live, item.id); else onClose(); };
		// A drawn diagram becomes an image of the skill (png) that keeps its drawing, so it can be edited again.
		if (drawSk) return h(DiagramEditor, { ctx, value: drawSk.value || null, busy, onCancel: () => setDrawSk(null), onSave: (val, png) => {
			setBusy(true);
			png().then((blob) => { const fd = new FormData(); fd.append('file', blob, 'diagram.png'); fd.append('diagram', JSON.stringify(Object.assign({}, val, { underlay: undefined }))); return media('', 'POST', fd); })
				.then((r) => { if (drawSk.n === 'new') return r; const it = r.items.find((x) => x.id === item.id); return media('/' + (it.media.length - 1), 'PATCH', { position: drawSk.n }).then(() => media('/' + (drawSk.n + 1), 'DELETE')); })
				.then(() => setDrawSk(null), (e) => { setBusy(false); if (e && e.message) setErr(e); setDrawSk(null); });
		} });
		return h(Dialog, {
			title: item ? __('Vaardigheid bewerken', 'online-basketball-coach') : __('Nieuwe vaardigheid', 'online-basketball-coach'), eyebrow: h('span', { className: 'obc-muted obc-small' }, __('Vaardighedenbibliotheek', 'online-basketball-coach')), onClose: close,
			foot: h(Fragment, null,
				item && h(Btn, { kind: 'danger', disabled: busy, onClick: () => window.confirm(__('Deze vaardigheid uit de bibliotheek en uit concepten verwijderen? Een vastgesteld plan houdt haar.', 'online-basketball-coach')) && go(api(url, { method: 'DELETE' })).then((r) => onSaved(r, null), () => {}) }, __('Verwijderen', 'online-basketball-coach')),
				h('span', { style: { flex: 1 } }),
				h(Btn, { kind: 'ghost', onClick: close }, __('Annuleren', 'online-basketball-coach')),
				h(Btn, { kind: 'primary', disabled: busy || !f.title.trim(), onClick: save }, busy ? __('Bezig…', 'online-basketball-coach') : item ? __('Opslaan', 'online-basketball-coach') : __('Toevoegen', 'online-basketball-coach'))),
		},
			h('div', { style: { padding: '0 24px' } }, h(ErrorNote, { error: err, onClose: () => setErr(null) })),
			h('div', { className: 'obc-dialog__body' },
				h('div', { style: { display: 'flex', flexDirection: 'column', gap: '14px', minWidth: 0 } },
					h(SkillFields, { bind, types: d.types, desc: { value: f.description, onChange: (v) => setF((o) => Object.assign({}, o, { description: v })) }, related: { options: relOptions, value: f.related, onChange: (v) => setF(Object.assign({}, f, { related: v })) }, lead: h(Fragment, null,
						parentField,
						item && item.current && h('p', { className: 'obc-hint', style: { margin: 0 } }, __('Wijzigingen gelden voor concepten; een vastgesteld plan verandert niet.', 'online-basketball-coach')),
						null) })),
				h('div', { style: { display: 'flex', flexDirection: 'column', gap: '22px', minWidth: 0 } },
				d.curator && f.shared !== false && h('section', { style: { display: 'flex', flexDirection: 'column', gap: '10px' } },
					h('h3', { className: 'obc-dialog__label' }, __('Leeftijdscategorie', 'online-basketball-coach')),
					d.draft ? h(Fragment, null,
						h('select', { className: 'obc-input', value: pl.start_id || '', 'aria-label': __('Begint in', 'online-basketball-coach'), onChange: (e) => { const sid = +e.target.value || 0; setPl({ start_id: sid, repeat_ids: pl.repeat_ids.filter((x) => sid && cIdx(x) > cIdx(sid)) }); } },
							h('option', { value: '' }, __('Niet in het concept', 'online-basketball-coach')), d.categories.map((c) => h('option', { key: c.id, value: c.id }, sprintf(__('Begint in %s', 'online-basketball-coach'), c.name)))),
						laterCats.length > 0 && h('div', { style: { display: 'flex', flexDirection: 'column', gap: '4px' } }, h('span', { className: 'obc-field__label' }, __('Herhalen in', 'online-basketball-coach')),
							laterCats.map((c) => h(Check, { key: c.id, label: c.name, checked: pl.repeat_ids.indexOf(c.id) >= 0, onChange: (v) => setPl({ start_id: pl.start_id, repeat_ids: v ? pl.repeat_ids.concat([c.id]) : pl.repeat_ids.filter((x) => x !== c.id) }) }))),
						h('span', { className: 'obc-muted obc-small' }, sprintf(__('Geldt voor %s. Een vastgesteld plan verandert niet.', 'online-basketball-coach'), d.draft.title)))
						: h('span', { className: 'obc-muted obc-small' }, __('Er is nog geen concept van het opleidingsplan. Maak er een onder Plan; daarna kies je hier de leeftijdscategorie.', 'online-basketball-coach')),
					item && item.current && h('span', { className: 'obc-muted obc-small' }, sprintf(__('In het vastgestelde plan: %s.', 'online-basketball-coach'), [item.current.start].concat(item.current.repeats).join(', ')))),
				h('section', { style: { display: 'flex', flexDirection: 'column', gap: '12px', minWidth: 0 } },
					optional(__('Afbeeldingen en video’s', 'online-basketball-coach')),
					item
						? h(SkillMediaList, { media: cur.media, busy, onError: setErr, onAdd: (x) => media('', 'POST', x), onRemove: (n) => media('/' + n, 'DELETE'), onMove: (n, pos) => media('/' + n, 'PATCH', { position: pos }), onDiagram: (i) => setDrawSk({ n: i, value: cur.media[i].diagram }) })
						: h(SkillMediaList, Object.assign({ media: pend.shown, busy, onError: setErr }, pend.handlers)),
					item && ctx.club.sport === 'basketball' && h('div', null, h(Btn, { disabled: busy, onClick: () => setDrawSk({ n: 'new', value: dgFollow((cur.media.filter((m) => m.diagram).slice(-1)[0] || {}).diagram) }) }, __('+ Diagram tekenen', 'online-basketball-coach'))),
					h('span', { className: 'obc-muted obc-small' }, item ? __('Afbeeldingen en video’s worden direct opgeslagen.', 'online-basketball-coach') : __('Je kunt ook zonder opslaan; ze worden toegevoegd zodra je de vaardigheid opslaat.', 'online-basketball-coach'))))));
	}

	const GENDER_CAT = { mixed: __('Gemengd', 'online-basketball-coach'), male: __('Jongens/heren', 'online-basketball-coach'), female: __('Meisjes/dames', 'online-basketball-coach') };
	const catAges = (c) => (c.age_max >= 99 ? sprintf(__('%d jaar en ouder', 'online-basketball-coach'), c.age_min) : c.age_min === c.age_max ? sprintf(__('%d jaar', 'online-basketball-coach'), c.age_min) : sprintf(__('%1$d–%2$d jaar', 'online-basketball-coach'), c.age_min, c.age_max));

	/** Age categories: the rulebook's, plus the club's own (G-team, recreanten) with their own limits. */
	function AgeCategories({ ctx }) {
		const [s, reload] = useLoad(() => api(ctx.base + '/categories'), [ctx.clubId]);
		const [edit, setEdit] = useState(null);
		const [err, setErr] = useState(null);
		if (s.error) return h(ErrorNote, { error: s.error });
		if (!s.data) return h(Loading);
		const items = s.data.items.slice().sort((a, b) => a.age_max - b.age_max || a.age_min - b.age_min || a.id - b.id);
		return h('div', { className: 'obc-stack' },
			h('p', { className: 'obc-hint' }, CFG.nbb ? __('De NBB-leeftijdscategorieën (U10 t/m senioren) staan er al. Voeg eigen groepen toe, zoals een G-team, recreanten of een talentgroep, met eigen leeftijdsgrenzen. Het opleidingsplan gebruikt ze als kolommen, van jong naar oud.', 'online-basketball-coach') : __('De standaard leeftijdscategorieën (U10 t/m senioren) staan er al. Voeg eigen groepen toe, zoals een G-team, recreanten of een talentgroep, met eigen leeftijdsgrenzen. Het opleidingsplan gebruikt ze als kolommen, van jong naar oud.', 'online-basketball-coach')),
			h(ErrorNote, { error: err, onClose: () => setErr(null) }),
			edit ? h(AgeCategoryForm, { key: edit.id || 'new', ctx, item: edit.id ? edit : null, onDone: () => { setEdit(null); reload(); }, onCancel: () => setEdit(null) })
				: h('div', { className: 'obc-actions' }, h(Btn, { kind: 'primary', onClick: () => setEdit({}) }, __('+ Leeftijdscategorie', 'online-basketball-coach')), !items.length && h(Btn, { onClick: () => api(ctx.base + '/categories/defaults', { method: 'POST' }).then(reload, setErr) }, __('Standaardcategorieën van de sport toevoegen', 'online-basketball-coach'))),
			h(Card, { pad: false }, h(Table, {
				rowKey: (r) => r.id, rows: items, empty: __('Nog geen leeftijdscategorieën.', 'online-basketball-coach'),
				columns: [
					{ key: 'name', label: __('Naam', 'online-basketball-coach'), render: (r) => h('strong', null, r.name) },
					{ key: 'code', label: __('Code', 'online-basketball-coach'), render: (r) => h('span', { className: 'obc-mono' }, r.code) },
					{ key: 'age', label: __('Leeftijd', 'online-basketball-coach'), render: catAges },
					{ key: 'gender', label: __('Teams', 'online-basketball-coach'), render: (r) => GENDER_CAT[r.gender] || '—' },
					{ key: 'src', label: __('Bron', 'online-basketball-coach'), render: (r) => h(Badge, { tone: r.custom ? 'info' : 'neutral' }, r.custom ? __('Eigen', 'online-basketball-coach') : CFG.nbb ? __('NBB', 'online-basketball-coach') : __('Standaard', 'online-basketball-coach')) },
					{ key: 'act', label: '', render: (r) => h('span', { className: 'obc-inline' },
						h(Btn, { size: 'sm', kind: 'ghost', onClick: () => setEdit(r) }, __('Bewerken', 'online-basketball-coach')),
						h(Btn, { size: 'sm', kind: 'ghost', onClick: () => destroy(ctx.base + '/categories/' + r.id, sprintf(__('Leeftijdscategorie "%s" verwijderen?', 'online-basketball-coach'), r.name)).then(() => { setErr(null); reload(); }, (e) => e && setErr(e)) }, __('Verwijderen', 'online-basketball-coach'))) },
				],
			})));
	}

	function AgeCategoryForm({ ctx, item, onDone, onCancel }) {
		const [f, bind] = useForm(item ? { name: item.name, code: item.code, age_min: item.age_min, age_max: item.age_max, gender: item.gender || 'mixed' } : { name: '', code: '', age_min: '', age_max: '', gender: 'mixed' });
		const [submit, busy, error] = useSubmit(() => api(ctx.base + '/categories' + (item ? '/' + item.id : ''), { method: item ? 'PATCH' : 'POST', data: f }), onDone);
		return h(Card, { title: item ? sprintf(__('%s bewerken', 'online-basketball-coach'), item.name) : __('Nieuwe leeftijdscategorie', 'online-basketball-coach') },
			item && !item.custom && h('p', { className: 'obc-hint' }, CFG.nbb ? __('Deze categorie komt uit de NBB-indeling. Je kunt de grenzen aanpassen aan je eigen groepen.', 'online-basketball-coach') : __('Dit is een standaardcategorie. Je kunt de grenzen aanpassen aan je eigen groepen.', 'online-basketball-coach')),
			h(FormGrid, { onSubmit: submit, onCancel, busy, error, submitLabel: item ? __('Opslaan', 'online-basketball-coach') : __('Toevoegen', 'online-basketball-coach') },
				h(Field, { label: __('Naam', 'online-basketball-coach') }, h('input', Object.assign({ className: 'obc-input', required: true, maxLength: 64, placeholder: __('Bijv. G-team', 'online-basketball-coach') }, bind('name')))),
				h(Field, { label: __('Code', 'online-basketball-coach') }, h('input', Object.assign({ className: 'obc-input', maxLength: 16, placeholder: __('Leeg = uit de naam', 'online-basketball-coach') }, bind('code')))),
				h(Field, { label: __('Vanaf leeftijd', 'online-basketball-coach') }, h('input', Object.assign({ className: 'obc-input', type: 'number', min: 0, max: 99, required: true }, bind('age_min')))),
				h(Field, { label: __('Tot en met leeftijd', 'online-basketball-coach') }, h('input', Object.assign({ className: 'obc-input', type: 'number', min: 0, max: 99, required: true }, bind('age_max'))), h('span', { className: 'obc-muted obc-small' }, __('99 = geen bovengrens', 'online-basketball-coach'))),
				h(Field, { label: __('Teams', 'online-basketball-coach') }, h('select', Object.assign({ className: 'obc-input' }, bind('gender')), Object.keys(GENDER_CAT).map((k) => h('option', { key: k, value: k }, GENDER_CAT[k]))))));
	}

	const TYPE_COLORS = ['#015c8c', '#b44a0f', '#2f6e22', '#5b6b78', '#6b4c9a', '#8a6d1f'];

	/** Skill categories (Techniek, Spelinzicht …) with their colour. */
	function SkillTypes({ ctx }) {
		const [s, reload] = useLoad(() => api(ctx.base + '/skills'), [ctx.clubId]);
		const [name, setName] = useState('');
		const [color, setColor] = useState(TYPE_COLORS[0]);
		const [err, setErr] = useState(null);
		if (s.error) return h(ErrorNote, { error: s.error });
		if (!s.data) return h(Loading);
		const run = (path, method, data) => api(ctx.base + '/plan-skill-types' + path, { method, data }).then(() => { setErr(null); reload(); }, (e) => { setErr(e); throw e; });
		const count = (t) => s.data.items.filter((x) => x.type && x.type.id === t.id).length;
		const swatches = (value, onPick, label) => h('span', { className: 'obc-inline', role: 'radiogroup', 'aria-label': label, style: { gap: '6px' } }, TYPE_COLORS.map((c) => h('button', { key: c, type: 'button', role: 'radio', 'aria-checked': value === c, 'aria-label': c, onClick: () => onPick(c), style: { width: '24px', height: '24px', borderRadius: '50%', background: c, border: '2px solid ' + (value === c ? 'var(--obc-ink)' : '#fff'), outline: '1px solid var(--obc-line)', cursor: 'pointer', padding: 0 } })));
		return h(Card, { title: __('Vaardigheidscategorieën', 'online-basketball-coach') },
			h('p', { className: 'obc-hint' }, __('Hiermee groepeer je de vaardigheden in het opleidingsplan, bijvoorbeeld Techniek, Spelinzicht, Fysiek en Houding. De kleur staat op elke vaardigheid.', 'online-basketball-coach')),
			h(ErrorNote, { error: err, onClose: () => setErr(null) }),
			h('ul', { className: 'obc-list obc-list--dense' }, s.data.types.map((t) => h('li', { key: t.id + '|' + t.name + '|' + t.color, className: 'obc-list__row', style: { gap: '12px', flexWrap: 'wrap' } },
				h('input', { className: 'obc-input obc-input--sm', defaultValue: t.name, maxLength: 60, 'aria-label': sprintf(__('Naam van %s', 'online-basketball-coach'), t.name), onBlur: (e) => e.target.value.trim() && e.target.value !== t.name && run('/' + t.id, 'PATCH', { name: e.target.value, color: t.color }).catch(() => {}), style: { maxWidth: '220px' } }),
				swatches(t.color, (c) => run('/' + t.id, 'PATCH', { name: t.name, color: c }).catch(() => {}), sprintf(__('Kleur van %s', 'online-basketball-coach'), t.name)),
				h('span', { className: 'obc-muted obc-small', style: { flex: 1 } }, sprintf(count(t) === 1 ? __('%d vaardigheid', 'online-basketball-coach') : __('%d vaardigheden', 'online-basketball-coach'), count(t))),
				h('button', { type: 'button', className: 'obc-iconbtn', onClick: () => window.confirm(sprintf(__('Categorie "%s" verwijderen? De vaardigheden blijven, zonder categorie.', 'online-basketball-coach'), t.name)) && run('/' + t.id, 'DELETE').catch(() => {}), 'aria-label': sprintf(__('%s verwijderen', 'online-basketball-coach'), t.name) }, '×')))),
			h('form', { className: 'obc-inline', style: { marginTop: '12px', gap: '12px', flexWrap: 'wrap' }, onSubmit: (e) => { e.preventDefault(); run('', 'POST', { name, color }).then(() => setName(''), () => {}); } },
				h('input', { className: 'obc-input', value: name, maxLength: 60, placeholder: __('Nieuwe categorie', 'online-basketball-coach'), onChange: (e) => setName(e.target.value), 'aria-label': __('Nieuwe categorie', 'online-basketball-coach'), style: { maxWidth: '220px' } }),
				swatches(color, setColor, __('Kleur', 'online-basketball-coach')),
				h('button', { type: 'submit', className: 'obc-btn obc-btn--secondary', disabled: !name.trim() }, __('Toevoegen', 'online-basketball-coach'))));
	}

	/* ---------------- wiki ---------------- */

	const wikiVideo = (u) => { let m = /(?:youtube\.com\/watch\?v=|youtu\.be\/|youtube\.com\/shorts\/)([A-Za-z0-9_-]{6,})/.exec(u || ''); if (m) return 'https://www.youtube-nocookie.com/embed/' + m[1]; m = /vimeo\.com\/(?:video\/)?(\d+)/.exec(u || ''); return m ? 'https://player.vimeo.com/video/' + m[1] : null; };
	const wikiEsc = (v) => String(v).replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
	// The image url may have its slashes encoded (plain permalinks: ?rest_route=%2Fobc%2Fv1…).
	const wikiImgIn = (html, url) => String(html || '').replace(/src="wikiimg:(\d+)"/g, (m, n) => 'src="' + wikiEsc(url.replace(/(\/|%2F)images(\/|%2F)0000/i, (x, a, b) => a + 'images' + b + n)) + '"');
	const wikiImgOut = (html) => String(html || '').replace(/src="[^"]*?(?:\/|%2F)wiki(?:\/|%2F)\d+(?:\/|%2F)images(?:\/|%2F)(\d+)[^"]*"/gi, 'src="wikiimg:$1"');
	/** Stored (cleaned) HTML → display: image URLs, video embeds for a link on its own line, [[Title]], [[vaardigheid:Naam]] and [[document:ID|Titel]] links. */
	function wikiRender(html, page, titles, docs) {
		return wikiImgIn(html, page.image_url)
			.replace(/<p>\s*(https:\/\/[^\s<]+)\s*<\/p>/g, (m, u) => { const src = wikiVideo(u.replace(/&amp;/g, '&')); return src ? '<div class="obc-wiki__video"><iframe src="' + wikiEsc(src) + '" title="Video" allow="fullscreen; picture-in-picture" allowfullscreen loading="lazy"></iframe></div>' : m; })
			.replace(/\[\[([^\]]{1,190})\]\]/g, (m, name) => {
				const t = name.trim(); const sk = /^vaardigheid:\s*(.+)$/i.exec(t);
				if (sk) return '<a href="#/vaardigheden">' + sk[1] + '</a>';
				const id = titles[t.replace(/&amp;/g, '&').toLowerCase()];
				return id ? '<a href="#/wiki/' + id + '">' + t + '</a>' : '<a href="#/wiki" class="is-missing" title="' + wikiEsc(__('Deze pagina bestaat nog niet', 'online-basketball-coach')) + '">' + t + '</a>';
			});
	}

	function Wiki({ ctx, id }) {
		const [t, , setTree] = useLoad(() => api(ctx.base + '/wiki'), [ctx.clubId]);
		const dl = { data: { items: [] } };
		const docs = {};
		((dl.data && dl.data.items) || []).forEach((x) => { docs[x.id] = x; });
		const [q, setQ] = useState('');
		const [hits, setHits] = useState(null);
		const [err, setErr] = useState(null);
		const [editNew, setEditNew] = useState(null);
		const [wImp, setWImp] = useState(false);
		const [tag, setTag] = useState('');
		const [open, setOpen] = useState({});
		useEffect(() => {
			const term = q.trim();
			if (term.length < 2) { setHits(null); return undefined; }
			const tm = setTimeout(() => api(ctx.base + '/wiki/search' + qs({ q: term })).then((r) => setHits(r.items), () => setHits([])), 250);
			return () => clearTimeout(tm);
		}, [q]);
		const page = (body, actions) => h(Page, { title: t.data && t.data.is_site ? __('Wiki voor alle coaches', 'online-basketball-coach') : __('Wiki', 'online-basketball-coach'), actions }, h(Fragment, null, t.data && t.data.is_site && h('p', { className: 'obc-hint', style: { margin: 0 } }, __('Pagina\'s die je hier maakt, zien alle coaches in hun wiki onder Voor alle coaches. Zij kunnen ze lezen, doorzoeken en ernaar linken, maar niet aanpassen.', 'online-basketball-coach')), body));
		const pdfBtn = (url) => url && h('a', { href: url, target: '_blank', rel: 'noopener', className: 'obc-btn obc-btn--secondary', title: __('De hele wiki met inhoudsopgave in één pdf', 'online-basketball-coach') }, __('Hele wiki als pdf', 'online-basketball-coach'));
		if (t.error) return page(h(ErrorNote, { error: t.error }));
		if (!t.data) return page(h(Loading));
		const d = t.data; const items = d.items;
		const titles = {}; items.forEach((x) => { titles[x.title.trim().toLowerCase()] = x.id; });
		const kids = (pid, site) => items.filter((x) => (x.parent_id || null) === (pid || null) && (pid || !!x.central === !!site)).sort((a, b) => a.sort - b.sort || a.id - b.id);
		const siteItems = items.filter((x) => x.central);
		const current = id && items.some((x) => x.id === id) ? id : (kids(null)[0] ? kids(null)[0].id : (kids(null, true)[0] ? kids(null, true)[0].id : null));
		const curItem = items.find((x) => x.id === current);
		const create = (parent) => {
			const title = window.prompt(parent ? __('Titel van de subpagina', 'online-basketball-coach') : __('Titel van de nieuwe pagina', 'online-basketball-coach'));
			if (!title || !title.trim()) return;
			api(ctx.base + '/wiki', { method: 'POST', data: { title: title.trim(), parent_id: parent || null } }).then((r) => { setTree(r); setEditNew(r.page.id); window.location.hash = '#/wiki/' + r.page.id; }, setErr);
		};
		const above = {};
		for (let x = items.find((y) => y.id === current), g = 0; x && x.parent_id && g < 50; x = items.find((y) => y.id === x.parent_id), g++) above[x.parent_id] = true;
		const branch = (pid, site) => {
			const list = kids(pid, site);
			if (!list.length) return null;
			return h('ul', { className: 'obc-wiki-tree' }, list.map((x) => {
				const has = items.some((y) => y.parent_id === x.id);
				const isOpen = has && (open[x.id] !== undefined ? open[x.id] : !!above[x.id]);
				return h('li', { key: x.id },
					h('div', { className: 'obc-wiki-tree__row' },
						has ? h('button', { type: 'button', className: cx('obc-wiki-tree__toggle', isOpen && 'is-open'), 'aria-expanded': isOpen, 'aria-label': sprintf(isOpen ? __('%s inklappen', 'online-basketball-coach') : __('%s uitklappen', 'online-basketball-coach'), x.title), onClick: () => setOpen((o) => Object.assign({}, o, { [x.id]: !isOpen })) }, '\u203A')
							: !pid && items.some((y) => !y.parent_id && items.some((z) => z.parent_id === y.id)) && h('span', { className: 'obc-wiki-tree__toggle', 'aria-hidden': true }),
						h('a', { href: '#/wiki/' + x.id, className: cx(x.id === current && 'is-active', !pid && 'is-chapter'), 'aria-current': x.id === current ? 'page' : undefined }, x.title)),
					isOpen && branch(x.id));
			}));
		};
		const tagCount = {};
		items.forEach((x) => (x.tags || []).forEach((t) => { const k = t.toLowerCase(); tagCount[k] = tagCount[k] || { name: t, n: 0 }; tagCount[k].n++; }));
		const allTags = Object.keys(tagCount).map((k) => tagCount[k]).sort((a, b) => a.name.localeCompare(b.name, LOCALE));
		const activeTag = tag && tagCount[tag.toLowerCase()] ? tag : '';
		const tagged = activeTag ? items.filter((x) => (x.tags || []).some((t) => t.toLowerCase() === activeTag.toLowerCase())).sort((a, b) => a.title.localeCompare(b.title, LOCALE)) : [];
		const pickTag = (t) => { setQ(''); setTag(activeTag && t.toLowerCase() === activeTag.toLowerCase() ? '' : t); };
		const list = hits
			? (hits.length
				? h('ul', { className: 'obc-wiki-tree' }, hits.map((x) => h('li', { key: x.id }, h('a', { href: '#/wiki/' + x.id, onClick: () => setQ('') }, h('strong', null, x.title), x.snippet && h('span', { className: 'obc-muted obc-small', style: { display: 'block', fontWeight: 400 } }, x.snippet)))))
				: h('p', { className: 'obc-muted obc-small', style: { margin: 0 } }, __('Niets gevonden.', 'online-basketball-coach')))
			: activeTag
				? h(Fragment, null,
					h('p', { className: 'obc-small', style: { margin: 0, display: 'flex', justifyContent: 'space-between', gap: '8px' } }, h('strong', null, sprintf(__('Tag: %s', 'online-basketball-coach'), activeTag)), h('button', { type: 'button', className: 'obc-link', style: { border: 0, background: 'none', padding: 0, cursor: 'pointer', font: 'inherit' }, onClick: () => setTag('') }, __('Alle pagina\'s', 'online-basketball-coach'))),
					d.pdf_url && h('a', { href: d.pdf_url + (d.pdf_url.indexOf('?') >= 0 ? '&' : '?') + 'tag=' + encodeURIComponent(activeTag), target: '_blank', rel: 'noopener', className: 'obc-btn obc-btn--secondary obc-btn--sm', style: { alignSelf: 'flex-start' } }, sprintf(__('Pdf van %s', 'online-basketball-coach'), activeTag)),
					h('ul', { className: 'obc-wiki-tree' }, tagged.map((x) => h('li', { key: x.id }, h('a', { href: '#/wiki/' + x.id, className: cx(x.id === current && 'is-active') }, x.title)))))
				: h(Fragment, null,
					items.some((x) => !x.central) ? branch(null) : h('p', { className: 'obc-muted obc-small', style: { margin: 0 } }, d.is_site ? __('Nog geen pagina\'s.', 'online-basketball-coach') : __('Nog geen eigen pagina\'s.', 'online-basketball-coach')),
					siteItems.length > 0 && h('div', { className: 'obc-wiki-site' }, h('span', { className: 'obc-nav__title obc-wiki-site__title' }, __('Voor alle coaches', 'online-basketball-coach')), branch(null, true)));
		return page(h(Fragment, null,
			h(ErrorNote, { error: err, onClose: () => setErr(null) }),
			wImp && h(ExchangeImport, { ctx, teams: null, onClose: () => setWImp(false), onDone: () => { setWImp(false); api(ctx.base + '/wiki').then(setTree, () => null); } }),
			h('div', { className: 'obc-wiki-layout' },
				h(Card, { pad: false },
					h('div', { className: 'obc-card__body', style: { gap: '10px' } },
						h('input', { className: 'obc-input', type: 'search', value: q, onChange: (e) => setQ(e.target.value), placeholder: __('Zoek in de wiki', 'online-basketball-coach'), 'aria-label': __('Zoeken in de wiki', 'online-basketball-coach') }),
						allTags.length > 0 && h('div', { className: 'obc-wiki-tags', role: 'group', 'aria-label': __('Filter op tag', 'online-basketball-coach') }, allTags.map((t) => h('button', { key: t.name, type: 'button', className: cx('obc-wiki-tag', activeTag && t.name.toLowerCase() === activeTag.toLowerCase() && 'is-on'), 'aria-pressed': activeTag && t.name.toLowerCase() === activeTag.toLowerCase() ? 'true' : 'false', onClick: () => pickTag(t.name) }, t.name, h('span', { className: 'obc-wiki-tag__n' }, t.n)))),
						list)),
				current
					? h(WikiPage, { key: current, ctx, id: current, titles, docs, items, pdfUrl: d.pdf_url, canWrite: d.can_write && !(curItem && curItem.central), onTag: pickTag, startEdit: editNew === current, onTree: setTree, onCreateChild: create, onDeleted: (r) => { setTree(r); window.location.hash = '#/wiki' + (r.parent_id ? '/' + r.parent_id : ''); } })
					: h(Card, null, h(Empty, null, d.can_write ? __('Je wiki is nog leeg. Leg hier je kennis vast, bijvoorbeeld je coachingsvisie, spelregels voor je team of aantekeningen van clinics.', 'online-basketball-coach') : __('De wiki is nog leeg.', 'online-basketball-coach'))))),
			h('span', { className: 'obc-inline' }, items.length > 0 && pdfBtn(d.pdf_url), d.can_write && h(Btn, { onClick: () => setWImp(true), title: __('Wikipagina\'s uit een exportbestand (.json)', 'online-basketball-coach') }, __('Importeren', 'online-basketball-coach')), d.can_write && h(Btn, { kind: 'primary', onClick: () => create(null) }, __('+ Pagina', 'online-basketball-coach'))));
	}

	function WikiPage({ ctx, id, titles, docs, items, pdfUrl, canWrite, startEdit, onTree, onCreateChild, onDeleted, onTag }) {
		const [s, , set] = useLoad(() => api(ctx.base + '/wiki/' + id), [id]);
		const [edit, setEdit] = useState(!!startEdit);
		const [err, setErr] = useState(null);
		const [note, setNote] = useState(null);
		if (s.error) return h(ErrorNote, { error: s.error });
		if (!s.data) return h(Loading);
		const p = s.data.page;
		const path = [];
		for (let x = items.find((y) => y.id === p.parent_id), g = 0; x && g < 50; x = items.find((y) => y.id === x.parent_id), g++) path.unshift(x);
		const subs = items.filter((x) => x.parent_id === id).sort((a, b) => a.sort - b.sort || a.id - b.id);
		const call = (sub, method, data) => api(ctx.base + '/wiki/' + id + sub, { method, data }).then((r) => { set(r); onTree(r); setErr(null); if (r.notice) setNote(r.notice); return r; }, (e) => { setErr(e); throw e; });
		const remove = () => { if (window.confirm(sprintf(__('Pagina "%s" verwijderen?', 'online-basketball-coach'), p.title))) api(ctx.base + '/wiki/' + id, { method: 'DELETE' }).then(onDeleted, setErr); };
		if (edit) return h(WikiEditor, { ctx, page: p, items, docs, error: err, onCancel: () => { setEdit(false); setErr(null); }, onSave: (data) => call('', 'PATCH', data).then(() => setEdit(false)) });
		return h(Card, null,
			path.length > 0 && h('div', { className: 'obc-muted obc-small' }, path.map((x, i) => h(Fragment, { key: x.id }, i > 0 && ' › ', h('a', { href: '#/wiki/' + x.id, className: 'obc-link' }, x.title)))),
			h('div', { style: { display: 'flex', gap: '12px', alignItems: 'flex-start', justifyContent: 'space-between', flexWrap: 'wrap' } },
				h('h2', { className: 'obc-card__title', style: { fontSize: '24px', margin: 0, textWrap: 'pretty' } }, p.title, p.central && h('span', { style: { marginLeft: 10, verticalAlign: 'middle' } }, h(Badge, { tone: 'accent' }, __('Voor alle coaches', 'online-basketball-coach')))),
				!canWrite && !p.central && subs.length > 0 && pdfUrl && h('a', { href: pdfUrl + (pdfUrl.indexOf('?') >= 0 ? '&' : '?') + 'root=' + id, target: '_blank', rel: 'noopener', className: 'obc-btn obc-btn--secondary obc-btn--sm' }, __('Pdf met subpagina\'s', 'online-basketball-coach')),
				canWrite && h('div', { className: 'obc-actions' },
					h(Btn, { size: 'sm', kind: 'primary', onClick: () => setEdit(true) }, __('Bewerken', 'online-basketball-coach')),
					h(Btn, { size: 'sm', onClick: () => onCreateChild(id) }, __('+ Subpagina', 'online-basketball-coach')),
					subs.length > 0 && pdfUrl && h('a', { href: pdfUrl + (pdfUrl.indexOf('?') >= 0 ? '&' : '?') + 'root=' + id, target: '_blank', rel: 'noopener', className: 'obc-btn obc-btn--secondary obc-btn--sm', title: __('Deze pagina met alle subpagina\'s als pdf', 'online-basketball-coach') }, __('Pdf', 'online-basketball-coach')),
					h(Btn, { size: 'sm', kind: 'ghost', title: __('Eén plek omhoog', 'online-basketball-coach'), 'aria-label': __('Omhoog', 'online-basketball-coach'), onClick: () => call('/move', 'POST', { dir: 'up' }).catch(() => {}) }, '↑'),
					h(Btn, { size: 'sm', kind: 'ghost', title: __('Eén plek omlaag', 'online-basketball-coach'), 'aria-label': __('Omlaag', 'online-basketball-coach'), onClick: () => call('/move', 'POST', { dir: 'down' }).catch(() => {}) }, '↓'),
					h(Btn, { size: 'sm', kind: 'danger', onClick: remove }, __('Verwijderen', 'online-basketball-coach')))),
			(p.tags || []).length > 0 && h('div', { className: 'obc-wiki-tags', 'aria-label': __('Tags', 'online-basketball-coach') }, p.tags.map((t) => h('button', { key: t, type: 'button', className: 'obc-wiki-tag', title: __('Toon alle pagina\'s met deze tag', 'online-basketball-coach'), onClick: () => onTag && onTag(t) }, t))),
			h('p', { className: 'obc-muted obc-small', style: { margin: 0 } }, p.updated_by ? sprintf(__('Laatst gewijzigd door %1$s op %2$s', 'online-basketball-coach'), p.updated_by, fmtDateTime(p.updated_at)) : sprintf(__('Laatst gewijzigd op %s', 'online-basketball-coach'), fmtDateTime(p.updated_at))),
			h(ErrorNote, { error: err, onClose: () => setErr(null) }),
			note && h(Alert, { tone: 'ok', onClose: () => setNote(null) }, note),
			p.body ? h('div', { className: 'obc-wiki', dangerouslySetInnerHTML: { __html: wikiRender(p.body, p, titles, docs) } }) : h('p', { className: 'obc-muted' }, canWrite ? __('Deze pagina is nog leeg. Klik op Bewerken om tekst toe te voegen.', 'online-basketball-coach') : __('Deze pagina is nog leeg.', 'online-basketball-coach')),
			subs.length > 0 && h('div', { style: { borderTop: '1px solid var(--obc-line)', paddingTop: '10px' } },
				h('strong', { className: 'obc-small' }, __('Subpagina\'s', 'online-basketball-coach')),
				h('ul', { style: { margin: '6px 0 0', paddingLeft: '20px' } }, subs.map((x) => h('li', { key: x.id }, h('a', { href: '#/wiki/' + x.id, className: 'obc-link' }, x.title))))));
	}



	function WikiEditor({ ctx, page, items, docs, error, onCancel, onSave }) {
		const rt = useRichText();
		const { ref, keep, insert } = rt;
		const fileRef = useRef(null);
		const [title, setTitle] = useState(page.title);
		const [parent, setParent] = useState(page.parent_id ? String(page.parent_id) : '');
		const [tags, setTags] = useState(page.tags || []);
		const [tagIn, setTagIn] = useState('');
		const known = [];
		items.forEach((x) => (x.tags || []).forEach((t) => { if (!known.some((k) => k.toLowerCase() === t.toLowerCase())) known.push(t); }));
		known.sort((a, b) => a.localeCompare(b, LOCALE));
		const addTag = (raw) => {
			const add = String(raw || '').split(',').map((t) => t.replace(/\s+/g, ' ').trim().slice(0, 40)).filter(Boolean)
				.map((t) => known.find((k) => k.toLowerCase() === t.toLowerCase()) || t);
			if (add.length) setTags((cur) => add.reduce((acc, t) => (acc.some((x) => x.toLowerCase() === t.toLowerCase()) || acc.length >= 15 ? acc : acc.concat([t])), cur));
			setTagIn('');
		};
		const [busy, setBusy] = useState(false);
		const [upErr, setUpErr] = useState(null);
		useEffect(() => {
			rt.init(wikiImgIn(page.body, page.image_url));
		}, []);
		const below = (pid) => [pid].concat(...items.filter((x) => x.parent_id === pid).map((x) => below(x.id)));
		const blocked = below(page.id);
		const tools = rt.baseTools.concat([
			[__('Wikipagina', 'online-basketball-coach'), () => { const n = window.prompt(__('Titel van de wikipagina', 'online-basketball-coach')); if (n && n.trim()) insert(wikiEsc('[[' + n.trim() + ']]')); }],
			[__('Vaardigheid', 'online-basketball-coach'), () => { const n = window.prompt(__('Naam van de vaardigheid', 'online-basketball-coach')); if (n && n.trim()) insert(wikiEsc('[[vaardigheid:' + n.trim() + ']]')); }],
			rt.tableTool,
			[__('Afbeelding', 'online-basketball-coach'), () => { keep(); if (fileRef.current) fileRef.current.click(); }],
			[__('Video', 'online-basketball-coach'), () => { const u = window.prompt(__('Link naar YouTube of Vimeo', 'online-basketball-coach')); if (!u) return; if (wikiVideo(u)) insert('<p>' + wikiEsc(u.trim()) + '</p><p><br></p>'); else window.alert(__('Alleen links van YouTube of Vimeo.', 'online-basketball-coach')); }],
		]);
		const upload = (f) => {
			if (!f) return;
			const fd = new FormData(); fd.append('file', f); setUpErr(null);
			docReq(ctx, '/wiki/' + page.id + '/images', 'POST', fd).then((r) => insert('<p><img src="' + wikiEsc(page.image_url.replace('/images/0000', '/images/' + r.n)) + '" alt=""></p>'), setUpErr);
			if (fileRef.current) fileRef.current.value = '';
		};
		const save = (e) => { e.preventDefault(); setBusy(true); onSave({ title: title.trim(), parent_id: parent ? Number(parent) : null, tags: tagIn.trim() ? tags.concat(tagIn.split(',').map((t) => t.trim()).filter(Boolean)) : tags, body: wikiImgOut(ref.current ? ref.current.innerHTML : '') }).then(() => setBusy(false), () => setBusy(false)); };
		return h(Card, { title: __('Pagina bewerken', 'online-basketball-coach') },
			h('form', { onSubmit: save, style: { display: 'flex', flexDirection: 'column', gap: '12px' } },
				h('div', { className: 'obc-form__grid' },
					h(Field, { label: __('Titel', 'online-basketball-coach') }, h('input', { className: 'obc-input', required: true, maxLength: 190, value: title, onChange: (e) => setTitle(e.target.value) })),
					h(Field, { label: __('Staat onder', 'online-basketball-coach') }, h('select', { className: 'obc-input', value: parent, onChange: (e) => setParent(e.target.value) },
						h('option', { value: '' }, __('— bovenaan —', 'online-basketball-coach')),
						byName(items.filter((x) => blocked.indexOf(x.id) < 0 && !x.central), 'title').map((x) => h('option', { key: x.id, value: x.id }, x.title))))),
				h('div', { className: 'obc-field' }, h('span', { className: 'obc-field__label' }, __('Tags', 'online-basketball-coach')),
					h('div', { className: 'obc-chips' },
						tags.map((t) => h('span', { key: t, className: 'obc-tag' }, t, h('button', { type: 'button', className: 'obc-tag__x', 'aria-label': sprintf(__('Tag %s verwijderen', 'online-basketball-coach'), t), onClick: () => setTags(tags.filter((x) => x !== t)) }, '×'))),
						tags.length < 15 && h('input', { className: 'obc-input', style: { width: 'auto', flex: '1 1 160px', minWidth: '140px' }, list: 'obc-wiki-taglist', value: tagIn, placeholder: tags.length ? __('Nog een tag', 'online-basketball-coach') : __('Bijv. Jeugd, Spelregels', 'online-basketball-coach'), 'aria-label': __('Tag toevoegen', 'online-basketball-coach'), maxLength: 40,
							onChange: (e) => { const v = e.target.value; if (v.indexOf(',') >= 0) addTag(v); else if (known.indexOf(v) >= 0 && e.nativeEvent && !e.nativeEvent.inputType) addTag(v); else setTagIn(v); },
							onKeyDown: (e) => { if (e.key === 'Enter') { e.preventDefault(); addTag(tagIn); } else if (e.key === 'Backspace' && !tagIn && tags.length) setTags(tags.slice(0, -1)); },
							onBlur: () => tagIn.trim() && addTag(tagIn) }),
						h('datalist', { id: 'obc-wiki-taglist' }, known.filter((k) => !tags.some((t) => t.toLowerCase() === k.toLowerCase())).map((k) => h('option', { key: k, value: k })))),
					h('span', { className: 'obc-hint' }, __('Typ een tag en druk op Enter of komma. Een pagina kan meerdere tags hebben.', 'online-basketball-coach'))),
				rt.toolbar(tools),
				rt.tableBar,
				h('input', { ref: fileRef, type: 'file', accept: 'image/png,image/jpeg', style: { display: 'none' }, onChange: (e) => upload(e.target.files[0]) }),
				h(ErrorNote, { error: upErr || error, onClose: () => setUpErr(null) }),
				rt.box(__('Tekst van de pagina', 'online-basketball-coach')),
				h('p', { className: 'obc-hint', style: { margin: 0 } }, __('Link naar een andere pagina met [[Titel]] en naar een vaardigheid met [[vaardigheid:Naam]]. Een YouTube- of Vimeo-link op een eigen regel wordt een video.', 'online-basketball-coach')),
				h('div', { className: 'obc-actions' },
					h('button', { type: 'submit', className: 'obc-btn obc-btn--primary', disabled: busy }, busy ? __('Opslaan…', 'online-basketball-coach') : __('Opslaan', 'online-basketball-coach')),
					h(Btn, { kind: 'ghost', onClick: onCancel }, __('Annuleren', 'online-basketball-coach')))));
	}


	/** Shared WYSIWYG editing (wiki, plan chapters): formatting via execCommand, a table bar, Tab between cells. */
	function useRichText() {
		const ref = useRef(null);
		const range = useRef(null);
		const [cell, setCell] = useState(null);
		const keep = () => {
			const sel = window.getSelection();
			if (!(sel && sel.rangeCount && ref.current && ref.current.contains(sel.anchorNode))) return;
			range.current = sel.getRangeAt(0).cloneRange();
			const n = sel.anchorNode.nodeType === 1 ? sel.anchorNode : sel.anchorNode.parentElement;
			const c = n && n.closest('td,th');
			setCell(c && ref.current.contains(c) ? c : null);
		};
		const caret = (el) => { if (!el) return; const r = document.createRange(); r.selectNodeContents(el); r.collapse(true); const sel = window.getSelection(); sel.removeAllRanges(); sel.addRange(r); keep(); };
		const blank = (tag) => { const c = document.createElement(tag); c.appendChild(document.createElement('br')); return c; };
		const tbl = {
			rowBelow: (c) => {
				const tr = c.closest('tr'), table = c.closest('table');
				const row = document.createElement('tr');
				for (let i = 0; i < tr.cells.length; i++) row.appendChild(blank('td'));
				if (tr.parentNode.tagName === 'THEAD') { const body = table.tBodies[0] || table.appendChild(document.createElement('tbody')); body.insertBefore(row, body.firstChild); }
				else tr.parentNode.insertBefore(row, tr.nextSibling);
				return row.cells[Math.min(c.cellIndex, row.cells.length - 1)];
			},
			colRight: (c) => {
				const idx = c.cellIndex;
				Array.prototype.forEach.call(c.closest('table').rows, (tr) => { const ref2 = tr.cells[idx + 1] || null; tr.insertBefore(blank(tr.parentNode.tagName === 'THEAD' ? 'th' : 'td'), ref2); });
				return c.parentNode.cells[idx + 1];
			},
			delRow: (c) => {
				const tr = c.closest('tr'), table = c.closest('table');
				const next = tr.nextElementSibling || tr.previousElementSibling;
				tr.remove();
				if (!table.querySelector('td,th')) { table.remove(); return null; }
				return next ? next.cells[Math.min(c.cellIndex, next.cells.length - 1)] : table.querySelector('td,th');
			},
			delCol: (c) => {
				const idx = c.cellIndex, tr = c.parentNode, table = c.closest('table');
				Array.prototype.forEach.call(table.rows, (r) => { if (r.cells[idx]) r.deleteCell(idx); });
				if (!table.querySelector('td,th')) { table.remove(); return null; }
				return tr.cells[Math.min(idx, tr.cells.length - 1)];
			},
			remove: (c) => { if (window.confirm(__('Hele tabel verwijderen?', 'online-basketball-coach'))) c.closest('table').remove(); return null; },
		};
		const tableAct = (fn) => { if (!cell || !ref.current || !ref.current.contains(cell)) return; const next = fn(cell); ref.current.focus(); if (next) caret(next); else setCell(null); };
		const onKey = (e) => {
			if (e.key !== 'Tab' || !cell || !ref.current.contains(cell)) return;
			e.preventDefault();
			const all = Array.prototype.slice.call(cell.closest('table').querySelectorAll('td,th'));
			const i = all.indexOf(cell);
			if (e.shiftKey) caret(all[i - 1] || cell);
			else caret(all[i + 1] || tbl.rowBelow(cell));
		};
		const cmd = (c, v) => {
			if (!ref.current) return;
			ref.current.focus();
			if (range.current) { const sel = window.getSelection(); sel.removeAllRanges(); sel.addRange(range.current); }
			document.execCommand(c, false, v);
			keep();
		};
		const insert = (markup) => cmd('insertHTML', markup);
		const baseTools = [
			[__('Kop', 'online-basketball-coach'), () => cmd('formatBlock', '<h2>')],
			[__('Subkop', 'online-basketball-coach'), () => cmd('formatBlock', '<h3>')],
			[__('Tekst', 'online-basketball-coach'), () => cmd('formatBlock', '<p>')],
			['B', () => cmd('bold'), { fontWeight: 700 }],
			['I', () => cmd('italic'), { fontStyle: 'italic' }],
			[__('• Lijst', 'online-basketball-coach'), () => cmd('insertUnorderedList')],
			[__('1. Lijst', 'online-basketball-coach'), () => cmd('insertOrderedList')],
			[__('Citaat', 'online-basketball-coach'), () => cmd('formatBlock', '<blockquote>')],
			[__('Link', 'online-basketball-coach'), () => { const u = window.prompt(__('Adres van de link (https://…)', 'online-basketball-coach'), 'https://'); if (u && /^https?:\/\/\S+$/.test(u.trim())) cmd('createLink', u.trim()); }],
		];
		const tableTool = [__('Tabel', 'online-basketball-coach'), () => insert('<table><thead><tr><th>' + __('Kolom 1', 'online-basketball-coach') + '</th><th>' + __('Kolom 2', 'online-basketball-coach') + '</th><th>' + __('Kolom 3', 'online-basketball-coach') + '</th></tr></thead><tbody><tr><td><br></td><td><br></td><td><br></td></tr><tr><td><br></td><td><br></td><td><br></td></tr></tbody></table><p><br></p>')];
		const init = (html) => {
			if (ref.current) ref.current.innerHTML = html || '<p><br></p>';
			try { document.execCommand('defaultParagraphSeparator', false, 'p'); } catch (e) { /* not supported */ }
		};
		const toolbar = (tools) => h('div', { role: 'toolbar', 'aria-label': __('Opmaak', 'online-basketball-coach'), style: { display: 'flex', gap: '6px', flexWrap: 'wrap' } },
					tools.map(([l, fn, st], i) => h('button', { key: i, type: 'button', className: 'obc-btn obc-btn--secondary obc-btn--sm', style: st, onMouseDown: (e) => e.preventDefault(), onClick: fn }, l)));
		const tableBar = cell && h('div', { role: 'toolbar', 'aria-label': __('Tabel', 'online-basketball-coach'), className: 'obc-inline', style: { gap: '6px', padding: '8px 10px', borderRadius: '8px', background: 'var(--obc-tint)' } },
					h('strong', { className: 'obc-small' }, __('Tabel', 'online-basketball-coach')),
					[[__('+ Rij eronder', 'online-basketball-coach'), tbl.rowBelow], [__('+ Kolom rechts', 'online-basketball-coach'), tbl.colRight], [__('Rij weg', 'online-basketball-coach'), tbl.delRow], [__('Kolom weg', 'online-basketball-coach'), tbl.delCol], [__('Tabel weg', 'online-basketball-coach'), tbl.remove, 'danger']].map(([l, fn, kind]) =>
						h('button', { key: l, type: 'button', className: 'obc-btn obc-btn--sm obc-btn--' + (kind || 'secondary'), onMouseDown: (e) => e.preventDefault(), onClick: () => tableAct(fn) }, l)),
					h('span', { className: 'obc-hint', style: { margin: 0 } }, __('Tab gaat naar de volgende cel; in de laatste cel komt er een rij bij.', 'online-basketball-coach')));
		const box = (label) => h('div', { ref, className: 'obc-wiki obc-wiki--edit', contentEditable: true, suppressContentEditableWarning: true, role: 'textbox', 'aria-multiline': 'true', 'aria-label': label, onKeyUp: keep, onMouseUp: keep, onBlur: keep, onKeyDown: onKey });
		return { ref, keep, cmd, insert, init, baseTools, tableTool, toolbar, tableBar, box, html: () => (ref.current ? ref.current.innerHTML : '') };
	}

	/* ---------------- season planning ---------------- */

	const SP_TONES = [['var(--obc-info-soft)', 'var(--obc-info)'], ['var(--obc-accent-soft)', 'var(--obc-accent-dark)'], ['var(--obc-ok-soft)', 'var(--obc-ok)'], ['var(--obc-tint)', 'var(--obc-ink)']];
	const spTone = (n) => SP_TONES[(n - 1) % SP_TONES.length];
	const spAdd = (d, n) => { const x = new Date(d + 'T12:00:00'); x.setDate(x.getDate() + n); return x.toISOString().slice(0, 10); };
	const spDate = (d) => (d ? new Date(d + 'T12:00:00').toLocaleDateString(LOCALE, { day: 'numeric', month: 'short' }) : '');
	const spRange = (b) => (b.from ? spDate(b.from) + ' – ' + spDate(spAdd(b.to, -2)) : __('geen weken', 'online-basketball-coach'));
	const spDot = (type) => h('i', { 'aria-hidden': true, style: { width: '8px', height: '8px', borderRadius: '50%', background: type ? type.color : 'var(--obc-line-2)', flexShrink: 0, display: 'inline-block' } });
	const spWeekLabel = (w) => sprintf(__('Week %1$d · %2$s', 'online-basketball-coach'), w.week, spDate(w.monday) + ' – ' + spDate(spAdd(w.monday, 4)));
	const spPill = (on) => ({ display: 'inline-flex', alignItems: 'center', gap: '5px', padding: '4px 10px', borderRadius: '999px', border: '1px solid ' + (on ? 'var(--obc-ink)' : 'var(--obc-line-2)'), background: on ? 'var(--obc-ink)' : 'transparent', color: on ? '#fff' : 'var(--obc-ink)', font: 'inherit', fontSize: '12px', fontWeight: 600, cursor: 'pointer' });

	/** Everyone in a coach workspace gets the coach route at a learning goal; the editors of the central bank the full page. */
	const isCoachSimple = (club) => !!club && club.kind !== 'central';

	/** The (at most two) game principles of a goal at an age, the one its skills are kern of first. */
	const lrnPrinciples = (ix, L, g, age) => {
		const n = {};
		// A principle where a skill is kern weighs more than one it only supports.
		L.skills.filter((s) => s.goal === g.code && s.ages[age]).forEach((s) => { const k = lrnIds(s.kern); lrnIds(s.pr).forEach((id) => { n[id] = (n[id] || 0) + (k.indexOf(id) >= 0 ? 3 : 1); }); });
		return Object.keys(n).sort((a, b) => n[b] - n[a]).map((id) => ix.pr[id]).filter((p) => p && p.ages[age]).slice(0, 2);
	};
	/** On a goal in Leerlijnen: per team of the trainer at this age, how far the goal is (skills already trained). */
	function LrnTeamProgress({ ctx, teams, goal, quiet, compact }) {
		const ids = teams.map((t) => t.id).join(',');
		const [s] = useLoad(() => (ids && true ? Promise.all(teams.map((t) => api(ctx.base + '/season-plan/trained' + qs({ season_id: ctx.seasonId || '', team_id: t.id })).catch(() => null))) : Promise.resolve([])), [ctx.clubId, ctx.seasonId, ids]);
		const [open, setOpen] = useState(null);
		const list = (s.data || []).filter((d) => d && d.team).map((d) => ({ team: d.team, g: (d.goals || []).find((x) => x.goal === goal) })).filter((x) => x.g && x.g.skills && x.g.skills.length && (!quiet || x.g.sessions.length));
		if (!list.length) return null;
		if (compact) return h('section', { className: 'obc-cg__box' }, h('h3', null, __('Teamvoortgang', 'online-basketball-coach')),
			list.map(({ team, g }) => { const pct = Math.round(trnSkillsDone(g.skills) / g.skills.length * 100); return h('div', { key: team.id, className: 'obc-cg__team' },
				h('div', { className: 'obc-cg__teamtop' }, h('strong', null, team.name), h('span', null, pct + '%')),
				h('div', { className: 'obc-cg__bar', role: 'progressbar', 'aria-valuenow': pct, 'aria-valuemin': 0, 'aria-valuemax': 100 }, h('span', { style: { width: pct + '%' } })),
				h('span', { className: 'obc-muted obc-small' }, g.sessions.length ? plural(g.sessions.length, __('In %d training', 'online-basketball-coach'), __('In %d trainingen', 'online-basketball-coach')) : __('Nog in geen training', 'online-basketball-coach')),
				h('span', { className: 'obc-muted obc-small' }, sprintf(__('%1$d van de %2$d vaardigheden getraind', 'online-basketball-coach'), trnSkillsDone(g.skills), g.skills.length))); }));
		return h('section', { className: 'obc-lrv-prog' },
			h('div', { className: 'obc-lrv-sechead' }, h('h3', null, __('Hoever is je team?', 'online-basketball-coach'))),
			list.map(({ team, g }) => h('div', { key: team.id, className: 'obc-card obc-lrv-prog__row' },
				h('button', { type: 'button', className: 'obc-lrv-prog__head', 'aria-expanded': open === team.id, onClick: () => setOpen(open === team.id ? null : team.id) },
					h('strong', null, team.name), h(TrnProgress, { skills: g.skills }),
					h('span', { className: 'obc-small obc-muted' }, g.sessions.length ? plural(g.sessions.length, __('in %d training', 'online-basketball-coach'), __('in %d trainingen', 'online-basketball-coach')) : __('nog in geen training', 'online-basketball-coach')),
					h('span', { className: 'obc-lrv-skill__more' }, open === team.id ? __('Minder', 'online-basketball-coach') + ' ▴' : __('Per vaardigheid', 'online-basketball-coach') + ' ▾')),
				open === team.id && h(TrnSkillList, { skills: g.skills }))));
	}

	/* ---------- Eigen vaardigheden (own skills of the club) ---------- */
	// The leerlijn per club, loaded once (an exercise page asks for it to name its game principles).
	const LRN_LOAD = {};
	const lrnLoad = (ctx) => LRN_LOAD[ctx.clubId] || (LRN_LOAD[ctx.clubId] = api(ctx.base + '/leerlijn').catch(() => { delete LRN_LOAD[ctx.clubId]; return null; }));	// The game principles an exercise fits: those its skills are the core (kern) of; most skills first.
	const exPrinciples = (L, it) => {
		const codes = ((it && it.lrn) || {}).skills || [];
		if (!L || !codes.length) return [];
		const roles = L.skills.some((x) => x.kern || x.basis);
		const n = {};
		L.skills.filter((x) => codes.indexOf(x.code) >= 0).forEach((x) => lrnIds(roles ? x.kern : x.pr).forEach((id) => { n[id] = (n[id] || 0) + 1; }));
		// Only principles of the exercise's own game moment (plus the overarching ones), at most three.
		const mom = { attack: 'Aanval', defense: 'Verdediging', to_attack: 'Transitie naar aanval', to_defense: 'Transitie naar verdediging' }[it.phase];
		return (L.principles || []).filter((p) => n[p.id] && (!mom || p.moment === mom || p.moment === 'Alle spelmomenten'))
			.sort((a, b) => (a.moment === 'Alle spelmomenten') - (b.moment === 'Alle spelmomenten') || n[b.id] - n[a.id] || String(a.name).localeCompare(String(b.name), LOCALE)).slice(0, 3);
	};
	/** How far a goal is: how many of its skills at this age were in a given training, as a bar with "2 van 4". */
	const trnSkillsDone = (skills) => (skills || []).filter((k) => k.n > 0).length;
	function TrnProgress({ skills }) {
		const n = (skills || []).length; if (!n) return null;
		const done = trnSkillsDone(skills); const pct = Math.round(done / n * 100);
		const tip = sprintf(__('%1$d van de %2$d vaardigheden van dit leerdoel zat al in een gegeven training', 'online-basketball-coach'), done, n);
		return h('span', { className: 'obc-trn-prog', title: tip },
			h('span', { className: 'obc-trn-prog__bar', role: 'progressbar', 'aria-valuemin': 0, 'aria-valuemax': 100, 'aria-valuenow': pct, 'aria-label': tip }, h('span', { style: { width: pct + '%' } })),
			h('span', { className: 'obc-trn-prog__pct', 'aria-hidden': true }, pct + '%'));
	}
	function TrnSkillList({ skills }) {
		return h('ul', { className: 'obc-trn-skills' }, skills.map((k) => h('li', { key: k.code, className: k.n ? 'is-done' : null },
			lrnDot(k.phase, 18), h('span', { className: 'obc-trn-skills__name' }, k.name),
			h('span', { className: 'obc-small ' + (k.n ? '' : 'obc-muted') }, k.n ? sprintf(__('%1$d× · laatst %2$s', 'online-basketball-coach'), k.n, spDate(k.last)) : __('nog niet getraind', 'online-basketball-coach')))));
	}
	const WP_STAGE = { A: __('Aanleren', 'online-basketball-coach'), T: __('Toepassen', 'online-basketball-coach'), V: __('Verbeteren', 'online-basketball-coach'), R: __('Terugblik', 'online-basketball-coach') };
	const WP_STAGE_HELP = {
		A: __('Basisvorm: de techniek oefenen zonder of met weinig tegenstand. Veel herhalingen, korte uitleg.', 'online-basketball-coach'),
		T: __('Met weerstand: de vaardigheid gebruiken in oefeningen met een tegenstander.', 'online-basketball-coach'),
		V: __('Spelvormen en small sided games: sneller en beter uitvoeren onder druk.', 'online-basketball-coach'),
		R: __('Alles van dit blok nog eens in spelvormen. Kijk wat blijft hangen en vul de blokevaluatie in.', 'online-basketball-coach'),
	};
	const WP_ROLE = [['accent', __('Accent: elke week', 'online-basketball-coach')], ['', __('Nieuw in dit blok', 'online-basketball-coach')], ['herhaling', __('Herhaling', 'online-basketball-coach')], ['doorlopend', __('Doorlopend', 'online-basketball-coach')], ['extra', __('Toegevoegd', 'online-basketball-coach')]];
	/** Weeks per stage [A, T, V, R] when no choice was made (same as WeekPlan::stages on the server). */
	const lcFirst = (t) => (t && /^[A-Z][a-z]/.test(t) ? t.charAt(0).toLowerCase() + t.slice(1) : t);
	/** Weekly plan per age category: per block the weeks with their stage, and per week the goals and the game principle. */
	/** Coach card (1 A4) of one block for the coach's own team, from the week plan: loads the team plan on click. */
	function SpCoachCardBtn({ ctx, team, block }) {
		const [d, setD] = useState(null);
		const [busy, setBusy] = useState(false);
		const [err, setErr] = useState(null);
		const open = () => { setBusy(true); setErr(null); api(ctx.base + '/season-plan/team' + qs({ season_id: ctx.seasonId || '', team_id: team })).then((r) => { setBusy(false); if (!r.coach) { setErr(__('Voor deze leeftijd is er geen coachkaart.', 'online-basketball-coach')); return; } setD(r); }, (e) => { setBusy(false); setErr(e && e.message ? e.message : __('De coachkaart kon niet geladen worden.', 'online-basketball-coach')); }); };
		const b = d && (d.blocks || []).find((x) => x.no === block);
		return h('div', { className: 'obc-wp__ccard' },
			h(Btn, { onClick: open, disabled: busy, title: __('Eén A4 met wat je als coach doet in iedere training van dit blok.', 'online-basketball-coach') }, busy ? __('Bezig…', 'online-basketball-coach') : __('Coachkaart afdrukken', 'online-basketball-coach')),
			err && h('span', { className: 'obc-small' }, err),
			d && b && h(CoachCardPrint, { club: ctx.club, who: d.team.name, season: d.season && d.season.name, age: d.age, block: b, goals: (d.goals || []).filter((g) => g.block === block), moments: (d.moments || {})[block], texts: d.coach, onClose: () => setD(null) }));
	}

	function SpWeekPlan({ ctx, coach }) {
		// The age and team you chose stay for the session; block and week not: coming in always shows this week (Luit, 26 dec.).
		const memKey = 'obc_wp_' + ctx.clubId;
		const mem = () => { try { return JSON.parse(window.sessionStorage.getItem(memKey) || '{}') || {}; } catch (e) { return {}; } };
		const keep = (k, set) => (v) => { set(v); try { window.sessionStorage.setItem(memKey, JSON.stringify(Object.assign(mem(), { [k]: v }))); } catch (e) { /* storage off */ } };
		const [cat, setCat0] = useBackState('SpWeekPlan.cat', () => mem().cat || null);
		const [blockNo, setBlockNo0] = useBackState('SpWeekPlan.block', null);
		const [pick, setPick0] = useBackState('SpWeekPlan.week', null);
		const [team, setTeam0] = useBackState('SpWeekPlan.team', () => mem().team || null);
		const setCat = keep('cat', setCat0), setBlockNo = keep('block', setBlockNo0), setPick = keep('week', setPick0), setTeam = keep('team', setTeam0);
		const [view, setView] = useBackState('SpWeekPlan.view', 'week');
		const [edit, setEdit] = useState(false);
		const [print, setPrint] = useState(null);
		const [s, , setS] = useLoad(() => api(ctx.base + '/season-plan/weken' + qs({ season_id: ctx.seasonId || '', category_id: cat || '' })), [ctx.clubId, ctx.seasonId, cat]);
		const d = s.data;
		if (s.error) return h(ErrorNote, { error: s.error });
		if (!d) return h(Loading);
		const catPick = d.categories.length > 0 && h('select', { className: 'obc-input', value: d.category_id || '', onChange: (e) => { setCat(+e.target.value); setPick(null); }, 'aria-label': __('Leeftijdscategorie', 'online-basketball-coach') },
			d.categories.map((c) => h('option', { key: c.id, value: c.id }, c.name + (c.teams ? '' : ' · ' + __('geen teams', 'online-basketball-coach')))));
		const viewSeg = d.blocks.length > 0 && h('div', { className: 'obc-seg', role: 'radiogroup', 'aria-label': __('Weergave', 'online-basketball-coach') }, [['week', __('Week', 'online-basketball-coach')], ['blok', __('Overzicht blok', 'online-basketball-coach')]].map(([k, l]) => h('button', { key: k, type: 'button', role: 'radio', 'aria-checked': view === k, className: cx('obc-seg__btn', view === k && 'is-active'), onClick: () => { setView(k); setEdit(false); } }, l)));
		const bar = h('div', { className: 'obc-toolbar' }, h('div', { className: 'obc-filters' }, catPick, viewSeg, !coach && d.age && h('span', { className: 'obc-muted obc-small' }, sprintf(__('Leerlijn %s', 'online-basketball-coach'), d.age))),
			d.blocks.length > 0 && h(Btn, { onClick: () => setPrint(view === 'blok' ? 'blok' : 'week') }, view === 'blok' ? __('Weekkaarten van dit blok', 'online-basketball-coach') : __('Weekkaart afdrukken', 'online-basketball-coach')));
		const intro = !coach && h('p', { className: 'obc-hint', style: { margin: 0 } }, __('Zo bouw je een blok op: eerst aanleren, dan toepassen met weerstand, dan verbeteren in spelvormen, en de laatste week een terugblik. Per week zie je welke leerdoelen aan de beurt zijn en welk spelprincipe je in de spelvorm coacht.', 'online-basketball-coach'));
		if (!d.categories.length) return h(Empty, null, __('Er zijn geen leeftijdscategorieën met een leeftijd uit de leerlijn (U10 tot en met U20).', 'online-basketball-coach'));
		if (!d.blocks.length) return h('div', { className: 'obc-stack' }, bar, h(Empty, null, __('Voor deze leeftijd staan nog geen leerdoelen in de seizoensplanning.', 'online-basketball-coach')));
		// A holiday week belongs to the block it falls in (or the one before it), so this week is always shown.
		const skips = d.skip || [];
		const inBlock = (x, m) => x.from && x.from <= m && m <= x.to;
		const blockOf = (m) => d.blocks.find((x) => x.weeks.some((y) => y.monday === m)) || d.blocks.find((x) => inBlock(x, m)) || d.blocks.filter((x) => x.from && x.from <= m).pop();
		const now = blockOf(d.today);
		const b = d.blocks.find((x) => x.no === blockNo) || now || d.blocks[0];
		const hols = skips.filter((m) => inBlock(b, m) || (b === now && m === d.today));
		const hol = (pick && hols.indexOf(pick) >= 0) ? pick : (!pick && b === now && hols.indexOf(d.today) >= 0 ? d.today : null);
		const w = b.weeks.find((x) => x.monday === pick) || b.weeks.find((x) => x.monday === d.today) || b.weeks.find((x) => x.monday > d.today) || b.weeks[0];
		const blockSeg = h('div', { className: 'obc-seg', role: 'radiogroup', 'aria-label': __('Blok', 'online-basketball-coach') }, d.blocks.map((x) => h('button', { key: x.no, type: 'button', role: 'radio', 'aria-checked': x.no === b.no, className: cx('obc-seg__btn', x.no === b.no && 'is-active'), onClick: () => { setBlockNo(x.no); setPick(null); setEdit(false); } }, sprintf(__('Blok %d', 'online-basketball-coach'), x.no), now && now.no === x.no ? ' •' : '')));
		const isoWeek = (m) => { const t = new Date(m + 'T12:00:00Z'); t.setUTCDate(t.getUTCDate() + 3 - ((t.getUTCDay() + 6) % 7)); const y = new Date(Date.UTC(t.getUTCFullYear(), 0, 4)); return 1 + Math.round(((t - y) / 864e5 - 3 + ((y.getUTCDay() + 6) % 7)) / 7); };
		const tiles = b.weeks.concat(hols.map((m) => ({ monday: m, week: isoWeek(m), stage: 'X', hol: true }))).sort((x, y) => (x.monday < y.monday ? -1 : 1));
		const strip = h('div', { className: 'obc-wp__strip', role: 'tablist', 'aria-label': __('Weken van dit blok', 'online-basketball-coach') }, tiles.map((x) => x.hol ? h('button', {
			key: x.monday, type: 'button', role: 'tab', 'aria-selected': x.monday === hol, className: cx('obc-wp__wk', 'obc-wp__wk--X', x.monday === hol && 'is-on', x.monday === d.today && 'is-now'),
			title: __('Vakantie', 'online-basketball-coach') + ' · ' + fmtDate(x.monday), onClick: () => { setPick(x.monday); setEdit(false); },
		}, h('span', { className: 'obc-wp__wkno' }, sprintf(__('wk %d', 'online-basketball-coach'), x.week)), h('span', { className: 'obc-wp__wkst' }, __('Vakantie', 'online-basketball-coach')), x.monday === d.today && h('span', { className: 'obc-wp__now' }, __('Deze week', 'online-basketball-coach'))) : h('button', {
			key: x.monday, type: 'button', role: 'tab', 'aria-selected': !hol && x === w, className: cx('obc-wp__wk', 'obc-wp__wk--' + x.stage, !hol && x === w && 'is-on', x.monday === d.today && 'is-now'),
			title: WP_STAGE[x.stage] + ' · ' + fmtDate(x.monday) + (x.changed ? ' · ' + __('aangepast', 'online-basketball-coach') : ''), onClick: () => { setPick(x.monday); setEdit(false); },
		}, h('span', { className: 'obc-wp__wkno' }, sprintf(__('wk %d', 'online-basketball-coach'), x.week)), h('span', { className: 'obc-wp__wkst' }, WP_STAGE[x.stage]), x.monday === d.today && h('span', { className: 'obc-wp__now' }, __('Deze week', 'online-basketball-coach')), x.changed && h('span', { className: 'obc-wp__dot', 'aria-hidden': true }))));
		const legend = !coach && h('div', { className: 'obc-wp__legend' }, ['A', 'T', 'V', 'R'].map((k, i) => b.stages[i] > 0 && h('span', { key: k, className: 'obc-wp__lg' }, h('i', { className: 'obc-wp__sw obc-wp__wk--' + k }), WP_STAGE[k] + ' ' + sprintf(b.stages[i] === 1 ? __('%d week', 'online-basketball-coach') : __('%d weken', 'online-basketball-coach'), b.stages[i]))),
			b.weeks.some((x) => x.changed) && h('span', { className: 'obc-wp__lg' }, h('i', { className: 'obc-wp__sw obc-wp__sw--dot' }), __('Aangepast', 'online-basketball-coach')));
		const printView = print && h(WeekCardPrint, { ctx, d, b, weeks: print === 'blok' ? b.weeks : [w], team: (d.teams || []).find((x) => x.id === team && x.mine) || (d.teams || []).find((x) => x.mine), onClose: () => setPrint(null) });
		if (view === 'blok') return h('div', { className: 'obc-stack' }, bar,
			h(Card, { title: sprintf(__('Blok %d', 'online-basketball-coach'), b.no) + (b.theme ? ' · ' + b.theme : '') + ' · ' + (d.categories.find((c) => c.id === d.category_id) || {}).name, aside: blockSeg },
				h(SpWeekOverview, { b, today: d.today, onOpen: (m) => { setPick(m); setView('week'); setEdit(!!d.pick); } })), printView);
		const p = w.principle;
		const tm = (d.teams || []).find((x) => x.id === team) || (d.teams || []).find((x) => x.mine) || (d.teams || [])[0];
		const toGoal = (code) => { if (tm) wkCtxSet(ctx.clubId, { age: d.age, team: tm.id, week: w.monday, mine: !!tm.mine }); go(lrnHash(d.age, code)); };
		const groups = WP_ROLE.map(([role, label]) => [label, w.goals.filter((g) => (g.role || '') === role)]).filter((x) => x[1].length);
		// For the coach: theme → learning goals → skills to learn, the theme of the main goal first.
		const themes = [];
		w.goals.slice().sort((x, y) => (y.goal === w.lead) - (x.goal === w.lead)).forEach((g) => {
			const key = g.theme || g.goal; let t = themes.find((x) => x.key === key);
			if (!t) themes.push(t = { key, name: g.theme_name || g.name, goals: [] });
			t.goals.push(g);
		});
		const coachGoals = themes.length ? h('div', { className: 'obc-wp__themes' }, themes.map((t) => h('section', { key: t.key, className: 'obc-wp__theme' },
			h('div', { className: 'obc-wp__tlabel' }, h('span', { className: 'obc-wp__lvl' }, __('Thema', 'online-basketball-coach')), h('strong', null, t.name)),
			t.goals.map((g) => h('div', { key: g.goal, className: cx('obc-wp__tgoal', g.goal === w.lead && 'is-lead') },
				h('div', { className: 'obc-wp__tgoalhead' },
					h('span', { className: 'obc-wp__lvl' }, __('Leerdoel', 'online-basketball-coach')),
					h('a', { href: '#/' + lrnHash(d.age, g.goal), className: 'obc-wp__gname', onClick: (e) => { e.preventDefault(); toGoal(g.goal); } }, g.name),
					g.goal === w.lead && h('span', { className: 'obc-wp__leadtag' }, __('Hoofddoel', 'online-basketball-coach'))),
				w.stage !== 'R' && g.skills.length > 0 && h('div', { className: 'obc-wp__tskills' },
					h('span', { className: 'obc-wp__lvl' }, __('Vaardigheden', 'online-basketball-coach')),
					h('ul', { className: 'obc-wp__tsklist' }, g.skills.map((k) => h('li', { key: k.code }, k.phase && lrnDot(k.phase, 16), h('span', null, h('span', { className: 'obc-wp__skname' }, k.name), k.phase && h('span', { className: 'obc-muted obc-small' }, ' ' + lcFirst(LRN_PH[k.phase]))))))))))))
			: h('p', { className: 'obc-muted' }, __('Deze week staan er geen leerdoelen.', 'online-basketball-coach'));
		const card = h('div', { className: 'obc-wp__card' },
			// For the coach only a plain bar: the week tile above already names the week and its stage.
			coach && h('div', { className: 'obc-wp__cardhead obc-wp__cardhead--coach obc-wp__cardhead--goals' },
				h('div', { className: 'obc-wp__cardtitle' },
					h('strong', { className: 'obc-wp__stage' }, __('Trainingsdoelen', 'online-basketball-coach')),
					b.theme && h('span', { className: 'obc-wp__stagehelp' }, sprintf(__('Blok %1$d: %2$s', 'online-basketball-coach'), b.no, b.theme))),
				tm && tm.mine && w.goals.length > 0 && h(SpCoachCardBtn, { key: tm.id + '-' + b.no, ctx, team: tm.id, block: b.no })),
			!coach && h('div', { className: 'obc-wp__cardhead obc-wp__wk--' + w.stage },
				h('div', { className: 'obc-wp__headrow' },
					h('span', { className: 'obc-wp__eyebrow' }, sprintf(__('Blokweek %1$d van %2$d · kalenderweek %3$d · %4$s', 'online-basketball-coach'), w.n, b.weeks.length, w.week, fmtDate(w.monday))),
					w.changed && h('span', { className: 'obc-wp__flag' }, '● ' + __('Aangepast', 'online-basketball-coach')),
					d.pick && !edit && h(Btn, { size: 'sm', onClick: () => setEdit(true) }, __('Week aanpassen', 'online-basketball-coach'))),
				h('strong', { className: 'obc-wp__stage' }, WP_STAGE[w.stage]),
				h('span', { className: 'obc-wp__stagehelp' }, WP_STAGE_HELP[w.stage])),
			w.note && !edit && h('p', { className: 'obc-wp__note' }, h('strong', null, __('Notitie:', 'online-basketball-coach') + ' '), w.note),
			edit ? h(SpWeekEdit, { key: w.monday, ctx, d, b, w, onDone: (r) => { if (r) setS(r); setEdit(false); } }) : h('div', { className: 'obc-wp__body' },
				coach ? coachGoals : h('div', { className: 'obc-wp__goals' }, groups.length ? groups.map(([label, list]) => h('section', { key: label, className: 'obc-wp__grp' },
					h('h4', { className: 'obc-wp__grph' }, label),
					h('ul', { className: 'obc-wp__list' }, list.map((g) => h('li', { key: g.goal, className: cx('obc-wp__goal', g.goal === w.lead && 'is-lead') },
						h('a', { href: '#/' + lrnHash(d.age, g.goal), className: 'obc-wp__gname', onClick: (e) => { e.preventDefault(); toGoal(g.goal); } }, g.name),
						g.goal === w.lead && h('span', { className: 'obc-wp__leadtag' }, __('Hoofddoel', 'online-basketball-coach')),
						w.stage !== 'R' && g.skills.length > 0 && h('ul', { className: 'obc-wp__skills' }, g.skills.map((k) => h('li', { key: k.code }, k.phase && lrnDot(k.phase, 16), ' ', k.name)))))))) : h('p', { className: 'obc-muted' }, __('Deze week staan er geen leerdoelen.', 'online-basketball-coach'))),
				p && !coach && h('aside', { className: 'obc-wp__prin' },
					h('span', { className: 'obc-wp__eyebrow' }, __('Spelprincipe in de spelvorm', 'online-basketball-coach')),
					p.moment && h('span', { className: 'obc-small obc-muted' }, p.moment),
					h('strong', { className: 'obc-wp__pname' }, p.name),
					p.coach && h('p', { className: 'obc-small', style: { margin: 0 } }, p.coach),
					!coach && p.rules.length > 0 && h('ul', { className: 'obc-wp__rules' }, p.rules.map((r, i) => h('li', { key: i }, adLine(r)))),
					!coach && p.question && h('p', { className: 'obc-wp__q' }, h('strong', null, __('Coachvraag', 'online-basketball-coach') + ' '), '“' + p.question + '”'),
					coach && w.lead && h('a', { href: '#/' + lrnHash(d.age, w.lead), className: 'obc-small', onClick: (e) => { e.preventDefault(); toGoal(w.lead); } }, __('Als-dan en coachvraag bij het hoofddoel', 'online-basketball-coach') + ' ›'))));
		const myCats = (d.mine || []).map((id) => d.categories.find((c) => c.id === id)).filter(Boolean);
		const noTeam = true && !tm && h('section', { className: 'obc-wp__trains' },
			h('h3', { className: 'obc-wp__trtitle' }, __('Trainingen deze week', 'online-basketball-coach')),
			h('p', { className: 'obc-muted', style: { margin: 0 } }, myCats.length
				? __('Per trainingsdag staat hier een training voor je team klaar. Je traint geen team van deze leeftijd; kies de leeftijd van je team:', 'online-basketball-coach')
				: __('Per trainingsdag staat hier een training voor je team klaar. Je hebt in dit seizoen nog geen team van deze leeftijd; maak er een aan onder Teams.', 'online-basketball-coach')),
			myCats.length > 0 && h('div', { className: 'obc-exchips' }, myCats.map((c) => h(Btn, { key: c.id, size: 'sm', onClick: () => { setCat(c.id); setPick(null); } }, c.name))));
		const modOff = false;
		const trains = tm && h('section', { className: cx('obc-wp__trains', coach && 'obc-wp__trains--coach') },
			h('div', { className: cx('obc-wp__trhead', coach && 'obc-wp__cardhead obc-wp__cardhead--coach') },
				h(coach ? 'strong' : 'h3', { className: coach ? 'obc-wp__stage' : 'obc-wp__trtitle' }, __('Trainingen deze week', 'online-basketball-coach')),
				d.teams.length > 1 ? h('select', { className: 'obc-input', value: tm.id, onChange: (e) => setTeam(+e.target.value), 'aria-label': __('Team', 'online-basketball-coach') }, d.teams.map((x) => h('option', { key: x.id, value: x.id }, x.name + (x.mine ? ' · ' + __('mijn team', 'online-basketball-coach') : ''))))
					: h('span', { className: 'obc-muted obc-small' }, tm.name)),
			!coach && h('p', { className: 'obc-hint', style: { margin: 0 } }, __('Per trainingsdag een training die klaarstaat: een warming-up met een tikspel of bewegingsspel, een spelvorm, oefenen op het leerdoel van die dag in de fase van deze week, weer een spelvorm met het spelprincipe en een korte terugblik met de coachvraag. Neem hem over en pas hem aan zoals je wilt.', 'online-basketball-coach')),
			coach ? h(SpWeekTrainList, { key: tm.id + '-' + w.monday, ctx, team: tm.id, week: w.monday, age: d.age, onGoal: toGoal })
				: h(SpWeekTrainings, { key: tm.id + '-' + w.monday, ctx, team: tm.id, week: w.monday, mine: tm.mine }));
		// A holiday week: shown as it is, with the next training week.
		const holCard = hol && h('div', { className: 'obc-wp__card obc-wp__hol' },
			h('div', { className: cx('obc-wp__cardhead', coach ? 'obc-wp__cardhead--coach' : 'obc-wp__wk--X') },
				h('strong', { className: 'obc-wp__stage' }, sprintf(__('Week %d: vakantie', 'online-basketball-coach'), isoWeek(hol))),
				h('span', { className: 'obc-wp__stagehelp' }, fmtDate(hol))),
			h('div', { className: 'obc-wp__body' }, h('p', { style: { margin: 0 } }, (() => {
				const next = d.blocks.reduce((a, x) => a.concat(x.weeks), []).find((x) => x.monday > hol);
				return next ? sprintf(__('Deze week is er geen training. Daarna gaat het verder met week %1$d (%2$s).', 'online-basketball-coach'), next.week, fmtDate(next.monday)) : __('Deze week is er geen training.', 'online-basketball-coach');
			})())));
		return h('div', { className: 'obc-stack' }, bar, intro,
			h(Card, { title: sprintf(__('Blok %d', 'online-basketball-coach'), b.no) + (b.theme ? ' · ' + b.theme : ''), aside: blockSeg },
				hol ? h('div', { className: 'obc-stack' }, strip, holCard) : h('div', { className: 'obc-stack' }, strip, legend, card, !edit && (trains || noTeam || modOff),
					d.can_edit && h('p', { className: 'obc-hint', style: { margin: 0 } }, __('Hoeveel weken elke fase krijgt, stel je per blok in onder Planning per leeftijd → Instellingen.', 'online-basketball-coach')))), printView);
	}
	/** Changes one week of the week plan (not offered in OBC yet): goals (order, main goal, move, add), game principle and a note. */
	function SpWeekEdit({ ctx, d, b, w, onDone }) {
		const [goals, setGoals] = useState(w.goals.map((g) => g.goal));
		const [lead, setLead] = useState(w.lead || '');
		const [moves, setMoves] = useState({});
		const [prin, setPrin] = useState(w.own ? w.own.principle : 0);
		const [note, setNote] = useState(w.note || '');
		const [busy, setBusy] = useState(false);
		const [err, setErr] = useState(null);
		const name = (code) => ((w.goals.find((g) => g.goal === code) || d.pick.goals.find((g) => g.goal === code) || {}).name || code);
		const sub = (code) => { const g = w.goals.find((x) => x.goal === code); return g ? g.skills.map((k) => k.name).join(' · ') : ''; };
		const added = (code) => !w.goals.some((g) => g.goal === code);
		const others = b.weeks.filter((x) => x.monday !== w.monday);
		const live = goals.filter((c) => !moves[c]);
		const lead2 = live.includes(lead) ? lead : (live[0] || '');
		const send = (data) => api(ctx.base + '/season-plan/weken/week', { method: 'PUT', data: Object.assign({ season_id: d.season.id, category_id: d.category_id }, data) });
		const save = () => {
			setBusy(true); setErr(null);
			const same = live.join() === w.goals.map((g) => g.goal).join();
			let chain = Promise.resolve(null);
			Object.keys(moves).forEach((code) => {
				const to = b.weeks.find((x) => x.monday === moves[code]);
				const list = to.goals.map((g) => g.goal);
				if (!list.includes(code)) chain = chain.then(() => send({ monday: to.monday, goals: list.concat([code]) }));
			});
			const data = { monday: w.monday, principle: prin || 0, note };
			if (!same || (w.own && w.own.goals)) data.goals = live;
			if (lead2 !== w.lead || data.goals) data.lead = lead2;
			chain.then(() => send(data)).then((r) => { setBusy(false); onDone(r); }, (e) => { setBusy(false); setErr(e); });
		};
		const reset = () => { setBusy(true); send({ monday: w.monday, reset: true }).then((r) => { setBusy(false); onDone(r); }, (e) => { setBusy(false); setErr(e); }); };
		const moveUp = (i) => { if (i <= 0) return; const l = goals.slice(); [l[i - 1], l[i]] = [l[i], l[i - 1]]; setGoals(l); };
		const free = d.pick.goals.filter((g) => !goals.includes(g.goal));
		return h('div', { className: 'obc-wp__edit' },
			h(ErrorNote, { error: err, onClose: () => setErr(null) }),
			h('div', { className: 'obc-wp__editbody' },
				h('div', null,
					h('h4', { className: 'obc-wp__grph' }, __('Leerdoelen deze week', 'online-basketball-coach')),
					h('ul', { className: 'obc-wp__list' }, goals.map((code, i) => moves[code]
						? h('li', { key: code, className: 'obc-wp__egoal is-moved' },
							h('div', null, h('span', { className: 'obc-wp__gname' }, name(code)), h('span', { className: 'obc-small obc-muted' }, ' · ' + sprintf(__('naar wk %d', 'online-basketball-coach'), b.weeks.find((x) => x.monday === moves[code]).week))),
							h(Btn, { size: 'sm', onClick: () => { const m = Object.assign({}, moves); delete m[code]; setMoves(m); } }, __('Terugzetten', 'online-basketball-coach')))
						: h('li', { key: code, className: cx('obc-wp__egoal', code === lead2 && 'is-lead', added(code) && 'is-added') },
							h('div', { className: 'obc-wp__egname' },
								h('span', { className: 'obc-wp__gname' }, name(code)),
								code === lead2 && h('span', { className: 'obc-wp__leadtag' }, __('Hoofddoel', 'online-basketball-coach')),
								added(code) && h('span', { className: 'obc-wp__leadtag' }, __('Toegevoegd', 'online-basketball-coach')),
								sub(code) && h('span', { className: 'obc-small obc-muted obc-wp__egsub' }, sub(code))),
							h('div', { className: 'obc-wp__etools' },
								h('button', { type: 'button', className: cx('obc-wp__ico', code === lead2 && 'is-on'), title: __('Maak hoofddoel', 'online-basketball-coach'), 'aria-label': sprintf(__('Maak %s het hoofddoel', 'online-basketball-coach'), name(code)), 'aria-pressed': code === lead2, onClick: () => setLead(code) }, code === lead2 ? '★' : '☆'),
								i > 0 && h('button', { type: 'button', className: 'obc-wp__ico', title: __('Hoger zetten', 'online-basketball-coach'), 'aria-label': sprintf(__('%s hoger zetten', 'online-basketball-coach'), name(code)), onClick: () => moveUp(i) }, '↑'),
								others.length > 0 && h('select', { className: 'obc-input obc-wp__esel', value: '', onChange: (e) => e.target.value && setMoves(Object.assign({}, moves, { [code]: e.target.value })), 'aria-label': sprintf(__('%s naar een andere week', 'online-basketball-coach'), name(code)) },
									h('option', { value: '' }, __('Naar week…', 'online-basketball-coach')), others.map((x) => h('option', { key: x.monday, value: x.monday }, sprintf(__('wk %d', 'online-basketball-coach'), x.week) + ' · ' + WP_STAGE[x.stage]))),
								h('button', { type: 'button', className: 'obc-wp__ico', title: __('Weghalen', 'online-basketball-coach'), 'aria-label': sprintf(__('%s weghalen', 'online-basketball-coach'), name(code)), onClick: () => setGoals(goals.filter((c) => c !== code)) }, '✕'))))),
					free.length > 0 && h('select', { className: 'obc-input', value: '', onChange: (e) => e.target.value && setGoals(goals.concat([e.target.value])), 'aria-label': __('Leerdoel toevoegen', 'online-basketball-coach'), style: { maxWidth: '100%' } },
						h('option', { value: '' }, '＋ ' + __('Leerdoel toevoegen', 'online-basketball-coach')), free.map((g) => h('option', { key: g.goal, value: g.goal }, g.name)))),
				h('div', { className: 'obc-stack' },
					h('label', { className: 'obc-field' }, h('span', { className: 'obc-label' }, __('Spelprincipe in de spelvorm', 'online-basketball-coach')),
						h('select', { className: 'obc-input', value: prin || '', onChange: (e) => setPrin(+e.target.value || 0) },
							h('option', { value: '' }, sprintf(__('Vanzelf: bij het hoofddoel%s', 'online-basketball-coach'), w.principle && !(w.own && w.own.principle) ? ' (' + w.principle.name + ')' : '')),
							d.pick.principles.map((p) => h('option', { key: p.id, value: p.id }, p.name + (p.moment ? ' · ' + p.moment : ''))))),
					h('label', { className: 'obc-field' }, h('span', { className: 'obc-label' }, __('Notitie bij deze week', 'online-basketball-coach')),
						h('textarea', { className: 'obc-input', rows: 3, maxLength: 500, value: note, onChange: (e) => setNote(e.target.value), placeholder: __('Bijvoorbeeld: laatste week voor de kerst, doe dan het hoofddoel en de spelvorm.', 'online-basketball-coach') })))),
			h('div', { className: 'obc-wp__editfoot' },
				w.changed ? h(Btn, { onClick: reset, disabled: busy }, '↺ ' + __('Terug naar automatisch', 'online-basketball-coach')) : h('span', { className: 'obc-muted obc-small' }, __('Deze week staat zoals het portaal hem verdeelt.', 'online-basketball-coach')),
				h('span', { className: 'obc-wp__editbtns' }, h(Btn, { onClick: () => onDone(null), disabled: busy }, __('Annuleren', 'online-basketball-coach')), h(Btn, { kind: 'primary', onClick: save, disabled: busy }, busy ? __('Opslaan…', 'online-basketball-coach') : __('Opslaan', 'online-basketball-coach')))));
	}
	/** All weeks of a block in one table: phase, main goal, other goals, game principle and the TC's note. */
	function SpWeekOverview({ b, today, onOpen }) {
		return h('div', { className: 'obc-stack' },
			h('div', { className: 'obc-tablewrap' }, h('table', { className: 'obc-table obc-wp__ov' },
				h('thead', null, h('tr', null, h('th', null, __('Week', 'online-basketball-coach')), h('th', null, __('Fase', 'online-basketball-coach')), h('th', null, __('Hoofddoel', 'online-basketball-coach')), h('th', null, __('Ook aan bod', 'online-basketball-coach')), h('th', null, __('Spelprincipe', 'online-basketball-coach')), h('th', null, __('Notitie', 'online-basketball-coach')))),
				h('tbody', null, b.weeks.map((w) => {
					const lead = w.goals.find((g) => g.goal === w.lead);
					return h('tr', { key: w.monday, className: cx(w.monday === today && 'is-now'), onClick: () => onOpen(w.monday), style: { cursor: 'pointer' } },
						h('td', { className: 'obc-nowrap' }, h('button', { type: 'button', className: 'obc-linkbtn', onClick: (e) => { e.stopPropagation(); onOpen(w.monday); } }, sprintf(__('wk %d', 'online-basketball-coach'), w.week)), w.changed && h('span', { className: 'obc-wp__dot is-inline', title: __('Aangepast', 'online-basketball-coach') })),
						h('td', null, h('span', { className: 'obc-wp__pill obc-wp__wk--' + w.stage }, WP_STAGE[w.stage])),
						h('td', null, w.stage === 'R' ? h('span', { className: 'obc-muted' }, __('Alle leerdoelen van het blok', 'online-basketball-coach')) : lead ? h('strong', { className: 'obc-wp__ovlead' }, lead.name) : '—'),
						h('td', null, w.stage === 'R' ? null : w.goals.filter((g) => g.goal !== w.lead).map((g) => h('span', { key: g.goal, className: 'obc-wp__chip' }, g.name))),
						h('td', null, w.principle ? w.principle.name : '—'),
						h('td', { className: 'obc-small obc-muted' }, w.note || ''));
				})))),
			h('p', { className: 'obc-hint', style: { margin: 0 } }, __('Klik op een week om hem te openen.', 'online-basketball-coach')));
	}
	/** Week cards on A4: per week the phase, the TC's note, goals with skills, the game principle and (own team) the trainings. */
	function WeekCardPrint({ ctx, d, b, weeks, team, onClose }) {
		const withTr = !!team && true;
		const [tr, setTr] = useState(withTr ? null : {});
		useEffect(() => {
			if (!withTr) return;
			Promise.all(weeks.map((w) => api(ctx.base + '/season-plan/weken/trainingen' + qs({ team_id: team.id, week: w.monday })).then((r) => [w.monday, r.trainings], () => [w.monday, []])))
				.then((l) => setTr(Object.fromEntries(l)));
		}, []);
		useEffect(() => {
			const key = (e) => { if (e.key === 'Escape') onClose(); };
			document.addEventListener('keydown', key);
			return () => { document.removeEventListener('keydown', key); document.body.classList.remove('obc-print-ex', 'obc-print-one'); };
		}, []);
		const club = ctx.club || {};
		const cat = (d.categories.find((c) => c.id === d.category_id) || {}).name || d.age;
		const doPrint = () => printPage({ title: [__('Weekkaart', 'online-basketball-coach'), cat, weeks.length > 1 ? sprintf(__('blok %d', 'online-basketball-coach'), b.no) : sprintf(__('week %d', 'online-basketball-coach'), weeks[0].week)].join(' '), classes: ['obc-print-ex', 'obc-print-one'], club });
		const sheet = (w) => {
			const end = new Date(w.monday + 'T12:00:00'); end.setDate(end.getDate() + 6);
			const p = w.principle;
			const list = (tr || {})[w.monday] || [];
			return h('article', { key: w.monday, className: 'obc-exprint__sheet obc-wkc' },
				h('header', { className: 'obc-mc__head' },
					h('span', { className: 'obc-mc__club' }, printLogo(club), club.name),
					h('span', { className: 'obc-mc__kick' }, [__('Weekkaart', 'online-basketball-coach'), cat, d.season && d.season.name].filter(Boolean).join(' · '))),
				h('h1', { className: 'obc-mc__title' }, sprintf(__('Week %1$d · %2$s t/m %3$s', 'online-basketball-coach'), w.week, fmtDate(w.monday), fmtDate(end.toISOString().slice(0, 10)))),
				h('p', { className: 'obc-muted', style: { margin: 0 } }, sprintf(__('Blok %1$d%2$s · blokweek %3$d van %4$d', 'online-basketball-coach'), b.no, b.theme ? ' · ' + b.theme : '', w.n, b.weeks.length)),
				h('div', { className: 'obc-wkc__stage obc-wp__wk--' + w.stage }, h('strong', null, WP_STAGE[w.stage]), ' — ' + lcFirst(WP_STAGE_HELP[w.stage])),
				w.note && h('p', { className: 'obc-wp__note' }, h('strong', null, __('Notitie:', 'online-basketball-coach') + ' '), w.note),
				h('div', { className: 'obc-wkc__cols' },
					h('section', { className: 'obc-wkc__box' }, h('h2', null, __('Leerdoelen deze week', 'online-basketball-coach')),
						w.goals.length ? w.goals.map((g) => h('div', { key: g.goal, className: 'obc-wkc__goal' },
							h('strong', null, (g.goal === w.lead ? '★ ' : '') + g.name),
							w.stage !== 'R' && g.skills.map((k) => h('div', { key: k.code, className: 'obc-wkc__sk' }, k.phase && lrnDot(k.phase, 15), ' ', k.name)))) : h('p', { className: 'obc-muted' }, __('Deze week staan er geen leerdoelen.', 'online-basketball-coach'))),
					p && h('section', { className: 'obc-wkc__box obc-wkc__prin' }, h('h2', null, __('Spelprincipe in de spelvorm', 'online-basketball-coach')),
						h('strong', null, p.name), p.coach && h('div', { className: 'obc-muted' }, p.coach),
						p.rules.map((r, i) => h('p', { key: i }, adLine(r))),
						p.question && h('p', null, h('strong', null, __('Coachvraag', 'online-basketball-coach') + ' '), '“' + p.question + '”'))),
				withTr && h('section', { className: 'obc-wkc__trains' }, h('h2', null, sprintf(__('Trainingen van %s deze week', 'online-basketball-coach'), team.name)),
					!tr ? h(Loading) : list.length ? list.map((t, i) => h('div', { key: i, className: 'obc-wkc__tr' }, h('p', null, h('strong', null, [t.date ? trDate(t.date) : null, xtDay(t)].filter(Boolean).join(' · ')), t.kind && h('span', null, ' · ' + (t.kind.n ? sprintf(__('Training %1$d · %2$s', 'online-basketball-coach'), t.kind.n, t.kind.label) : t.kind.label))), h(XtTable, { t })))
						: h('p', { className: 'obc-muted' }, __('Geen training deze week (geen leerdoelen of vakantie).', 'online-basketball-coach'))));
		};
		const bar = h('div', { className: 'obc-exprint__bar' },
			h('strong', { style: { flex: 1 } }, weeks.length > 1 ? sprintf(__('Weekkaarten blok %d (A4)', 'online-basketball-coach'), b.no) : __('Weekkaart (A4)', 'online-basketball-coach')),
			h(Btn, { onClick: onClose }, __('Sluiten', 'online-basketball-coach')),
			h(Btn, { kind: 'primary', onClick: doPrint, disabled: !tr }, __('Afdrukken of PDF opslaan', 'online-basketball-coach')));
		const view = h('div', { className: 'obc-exprint' }, bar, weeks.map(sheet));
		return wp.element.createPortal ? wp.element.createPortal(h('div', { className: 'obc-app obc-rb-portal' }, view), document.body) : view;
	}

	/** Ready trainings of a team for one week of the week plan: one per training day, to take over as a training. */
	/** The week a coach looks at in the weekplanning, so the goal page makes that week's trainings. */
	function wkCtxGet(club) { try { return JSON.parse(window.sessionStorage.getItem('obc_wk_' + club) || 'null'); } catch (e) { return null; } }
	function wkCtxSet(club, v) { try { window.sessionStorage.setItem('obc_wk_' + club, JSON.stringify(v)); } catch (e) { /* storage off */ } }
	/** For the coach: the trainings of the week in one line each; he makes them at the goal, after reading it. */
	function SpWeekTrainList({ ctx, team, week, age, onGoal }) {
		const [s] = useLoad(() => api(ctx.base + '/season-plan/weken/trainingen' + qs({ team_id: team, week })), [team, week]);
		const d = s.data;
		if (s.error) return h(ErrorNote, { error: s.error });
		if (!d) return h(Loading);
		if (!d.trainings.length) return h('p', { className: 'obc-muted obc-small', style: { margin: 0 } }, __('Voor deze week is er geen training te maken: er staan geen leerdoelen of het is een vakantieweek.', 'online-basketball-coach'));
		const lead = d.trainings[0].goal;
		const dayOf = (t) => (t.date ? new Date(t.date + 'T12:00:00') : null);
		return h('div', { className: 'obc-wp__tlist' },
			h('p', { className: 'obc-wp__tintro' }, __('Lees eerst het hoofddoel. Daar maak je ook je trainingen, met het voorstel van deze week.', 'online-basketball-coach')),
			h('ul', { className: 'obc-wp__tdays' }, d.trainings.map((t, i) => {
				const dt = dayOf(t), given = (t.existing || []).some((e) => e.status === 'given'), isLead = t.goal.goal === lead.goal;
				return h('li', { key: i },
					h('a', { className: cx('obc-wp__tday', given && 'is-given'), href: '#/' + lrnHash(age, t.goal.goal), onClick: (e) => { e.preventDefault(); onGoal(t.goal.goal); } },
						h('span', { className: 'obc-wp__tdate', 'aria-hidden': !dt },
							h('span', { className: 'obc-wp__tdow' }, dt ? dt.toLocaleDateString('nl-NL', { weekday: 'short' }) : (xtDay(t).split(' · ')[0] || '').slice(0, 2)),
							dt && h('span', { className: 'obc-wp__tdnum' }, dt.getDate()),
							dt && h('span', { className: 'obc-wp__tmon' }, dt.toLocaleDateString('nl-NL', { month: 'short' }))),
						h('span', { className: 'obc-wp__tmain' },
							h('span', { className: cx('obc-wp__tkind', t.kind && 'is-' + t.kind.type) }, [t.kind && t.kind.n ? sprintf(__('Training %d', 'online-basketball-coach'), t.kind.n) : null, t.kind ? t.kind.label : null].filter(Boolean).join(' · ')),
							h('span', { className: 'obc-wp__tgoal' }, t.goal.name, isLead && h('span', { className: 'obc-wp__leadtag' }, __('Hoofddoel', 'online-basketball-coach')))),
						given ? h('span', { className: 'obc-wp__given' }, '✓ ' + __('gegeven', 'online-basketball-coach')) : h('span', { className: 'obc-wp__tgo', 'aria-hidden': true }, '›')));
			})),
			h('div', null, h(Btn, { kind: 'primary', onClick: () => onGoal(lead.goal) }, sprintf(__('Naar het hoofddoel: %s', 'online-basketball-coach'), lead.name) + ' →')));
	}
	function SpWeekTrainings({ ctx, team, week, mine }) {
		const [s] = useLoad(() => api(ctx.base + '/season-plan/weken/trainingen' + qs({ team_id: team, week })), [team, week]);
		const [day, setDay] = useBackState('SpWeekTrainings.day', 0);
		const d = s.data;
		if (s.error) return h(ErrorNote, { error: s.error });
		if (!d) return h(Loading);
		if (!d.trainings.length) return h('p', { className: 'obc-muted obc-small', style: { margin: 0 } }, __('Voor deze week is er geen training te maken: er staan geen leerdoelen of het is een vakantieweek.', 'online-basketball-coach'));
		const t = d.trainings[Math.min(day, d.trainings.length - 1)];
		const take = () => { try { window.sessionStorage.setItem(TR_NEW, JSON.stringify({ team, date: t.date, blocks: t.blocks, title: t.title, label: sprintf(__('Uit de weekplanning: %s', 'online-basketball-coach'), t.title) })); } catch (e) { /* private mode */ } go('trainingen'); };
		const have = t.existing || [];
		const given = have.find((x) => x.status === 'given');
		return h('div', { className: 'obc-stack obc-wp__tr' },
			d.trainings.length > 1 && h('div', { className: 'obc-seg', role: 'radiogroup', 'aria-label': __('Trainingsdag', 'online-basketball-coach') }, d.trainings.map((x, i) => h('button', { key: i, type: 'button', role: 'radio', 'aria-checked': i === day, className: cx('obc-seg__btn', i === day && 'is-active'), onClick: () => setDay(i) },
				xtDay(x).split(' · ')[0], x.kind && x.kind.n ? ' · ' + sprintf(__('Training %d', 'online-basketball-coach'), x.kind.n) : '', (x.existing || []).some((e) => e.status === 'given') ? ' ✓' : ''))),
			t.kind && h('div', { className: cx('obc-wp__kind', 'is-' + t.kind.type) },
				h('span', { className: 'obc-wp__kindlabel' }, t.kind.n ? sprintf(__('Training %1$d · %2$s', 'online-basketball-coach'), t.kind.n, t.kind.label) : t.kind.label),
				h('span', { className: 'obc-small' }, t.kind.type === 'learn'
					? __('Oefenen op de vaardigheden in de fase van de week, met een gerichte aanwijzing per oefening.', 'online-basketball-coach')
					: t.kind.n === 2 ? __('Hetzelfde leerdoel als training 1, nu in wedstrijdgerichte spelvormen van klein naar groot. Spelers kiezen zelf; jij kijkt en stelt de coachvraag.', 'online-basketball-coach')
						: __('Vooral spelvormen, op een ander leerdoel van de week.', 'online-basketball-coach'))),
			h('p', { style: { margin: 0 } }, h('strong', null, t.title), h('span', { className: 'obc-muted obc-small' }, ' · ' + [t.date ? trDate(t.date) : null, xtDay(t)].filter(Boolean).join(' · '))),
			h(XtTable, { t, links: true }),
			have.length > 0 && h('p', { className: cx('obc-small', 'obc-wp__have', given && 'is-given'), style: { margin: 0 } },
				given ? __('Gegeven:', 'online-basketball-coach') : __('Op deze dag staat al een training:', 'online-basketball-coach'), ' ',
				have.map((x, i) => h(Fragment, { key: x.id }, i > 0 && ', ', h('a', { href: '#/trainingen/' + x.id }, x.title || __('Training', 'online-basketball-coach'))))),
			!mine && !given && h('p', { className: 'obc-muted obc-small', style: { margin: 0 } }, __('Overnemen als training kan de trainer van dit team.', 'online-basketball-coach')),
			d.can_take && mine && !given && h('div', null, h(Btn, { kind: have.length ? 'secondary' : 'primary', onClick: take }, t.date ? sprintf(__('Overnemen als training op %s', 'online-basketball-coach'), trDate(t.date)) : __('Overnemen als training', 'online-basketball-coach'))));
	}
	function SeasonPlan({ ctx }) {
		const edit = ctx.can('document.write');
		const tabs = (CFG.leerlijn ? [['week', __('Per week', 'online-basketball-coach')]] : []).concat([['team', __('Per team', 'online-basketball-coach')]]).concat(edit || ctx.can('team.read') ? [['plan', __('Planning per leeftijd', 'online-basketball-coach')]] : []).concat(CFG.leerlijn ? [['trained', __('Wat is getraind', 'online-basketball-coach')]] : []);
		// A coach starts in the week plan: what to train this week.
		const [tab, setTab] = useBackState('SeasonPlan.tab', CFG.leerlijn ? 'week' : edit ? 'plan' : 'team');
		return h(Page, { eyebrow: ctx.season ? sprintf(__('Seizoen %s', 'online-basketball-coach'), ctx.season.name) : null, title: __('Planbord', 'online-basketball-coach') },
			tabs.length > 1 && h(Tabs, { tabs, value: tab, onChange: setTab }),
			tab === 'week' ? h(SpWeekPlan, { ctx, coach: isCoachSimple(ctx.club) }) : tab === 'plan' ? h(SeasonPlanBoard, { ctx }) : tab === 'trained' ? h(SpTrained, { ctx }) : h(SeasonPlanTeam, { ctx }));
	}

	/* ---------- what a team has trained (leerlijn) ---------- */

	const TRN_ST = {
		open: ['accent', __('Nog niet getraind', 'online-basketball-coach')],
		stale: ['warn', __('Lang niet herhaald', 'online-basketball-coach')],
		ok: ['ok', __('Getraind', 'online-basketball-coach')],
		ahead: ['info', __('Al begonnen', 'online-basketball-coach')],
		later: ['neutral', __('Later gepland', 'online-basketball-coach')],
		extra: ['info', __('Niet gepland', 'online-basketball-coach')],
		none: ['neutral', __('Niet gepland', 'online-basketball-coach')],
	};
	const trnMonday = (d) => { const x = new Date(d + 'T12:00:00'); return spAdd(d, -((x.getDay() + 6) % 7)); };
	const trnOpenGoal = (age, g) => { go(lrnHash(age, g.goal)); };

	/** Status of every goal of a team: planned block started (and ended) or not, trained or not, how long ago. */
	const trnRows = (d) => d.goals.map((g) => {
		const k = g.sessions.length, last = k ? g.sessions[k - 1].date : null;
		const b = g.block ? d.blocks.find((x) => x.no === g.block) : null;
		const started = !!(b && b.from && b.from <= d.today), ended = !!(b && b.to && b.to < d.today);
		const status = g.block && started ? (!k ? 'open' : ended && last < spAdd(d.today, -42) ? 'stale' : 'ok') : g.block ? (k ? 'ahead' : 'later') : (k ? 'extra' : 'none');
		return Object.assign({}, g, { k, last, status, started });
	});

	function SpTrained({ ctx }) {
		const [team, setTeam] = useState(null);
		const [mode, setMode] = useState('team');
		const [filter, setFilter] = useState('all');
		const [open, setOpen] = useState(null);
		const [s] = useLoad(() => api(ctx.base + '/season-plan/trained' + qs({ season_id: ctx.seasonId || '', team_id: team || '' })), [ctx.clubId, ctx.seasonId, team]);
		const d = s.data;
		if (s.error) return h(ErrorNote, { error: s.error });
		if (!d) return h(Loading);
		const seg = d.can_club && h('div', { className: 'obc-seg', role: 'radiogroup', 'aria-label': __('Weergave', 'online-basketball-coach') }, [['team', __('Team', 'online-basketball-coach')], ['club', __('Clubbreed', 'online-basketball-coach')]].map(([k, l]) => h('button', { key: k, type: 'button', role: 'radio', 'aria-checked': mode === k, className: cx('obc-seg__btn', mode === k && 'is-active'), onClick: () => setMode(k) }, l)));
		const intro = h('p', { className: 'obc-hint', style: { margin: 0 } }, __('Uit je gegeven trainingen: welke leerdoelen getraind zijn, hoe vaak en wanneer. Dat komt uit de oefeningen en wat je bevestigt bij “Training gegeven”.', 'online-basketball-coach'));
		if (mode === 'club') return h('div', { className: 'obc-stack' }, h('div', { className: 'obc-toolbar' }, seg), h(SpTrainedClub, { ctx, onTeam: (id) => { setTeam(id); setMode('team'); } }));
		const teamPick = d.teams.length > 1 ? h('select', { className: 'obc-input', value: d.team ? d.team.id : '', onChange: (e) => { setTeam(+e.target.value); setOpen(null); }, 'aria-label': __('Team', 'online-basketball-coach') }, d.teams.map((x) => h('option', { key: x.id, value: x.id }, x.name + (x.mine ? ' · ' + __('mijn team', 'online-basketball-coach') : '')))) : d.team && h('strong', null, d.team.name);
		const bar = h('div', { className: 'obc-toolbar' }, h('div', { className: 'obc-filters' }, teamPick, d.team && d.team.category && h('span', { className: 'obc-muted obc-small' }, d.team.category)), seg);
		if (!d.team) return h('div', { className: 'obc-stack' }, bar, h(Empty, null, __('Je bent in dit seizoen nog niet als trainer aan een team gekoppeld.', 'online-basketball-coach')));
		if (!d.age) return h('div', { className: 'obc-stack' }, bar, h(Empty, null, __('Dit team heeft geen leeftijd uit de leerlijn (U10 tot en met U20).', 'online-basketball-coach')));
		const rows = trnRows(d);
		const plan = rows.filter((r) => r.block && r.started);
		const done = plan.filter((r) => r.k > 0).length;
		const F = { all: () => true, attn: (r) => r.status === 'open' || r.status === 'stale', ok: (r) => r.status === 'ok', out: (r) => r.status === 'ahead' || r.status === 'extra' };
		const nAttn = rows.filter(F.attn).length, nOut = rows.filter(F.out).length;
		const shown = rows.filter(F[filter]);
		const started = d.blocks.filter((b) => b.from && b.from <= d.today).map((b) => b.no);
		const stat = (label, value, sub, tone) => h('div', { className: 'obc-trn-stat' }, h('span', { className: 'obc-small obc-muted' }, label), h('strong', { className: 'obc-trn-stat__v', style: tone ? { color: tone } : null }, value), sub);
		const pct = plan.length ? Math.round(done / plan.length * 100) : 0;
		const strip = (r) => {
			const cnt = {}; r.sessions.forEach((x) => { const m = trnMonday(x.date); cnt[m] = (cnt[m] || 0) + 1; });
			return h('span', { className: 'obc-trn-strip', 'aria-hidden': true }, d.weeks.map((w) => {
				const c = cnt[w.monday] || 0, inB = r.block && w.block === r.block;
				return h('span', { key: w.monday, title: spWeekLabel(w) + (c ? ' · ' + sprintf(__('%d× getraind', 'online-basketball-coach'), c) : inB ? ' · ' + __('gepland', 'online-basketball-coach') : w.skip ? ' · ' + __('vakantie', 'online-basketball-coach') : ''), className: cx('obc-trn-wk', c > 1 ? 'is-2' : c ? 'is-1' : inB ? 'is-plan' : w.skip ? 'is-skip' : null, w.monday === d.today && 'is-now') });
			}));
		};
		const row = (r) => {
			const isOpen = open === r.goal;
			const st = TRN_ST[r.status];
			return h(Fragment, { key: r.goal },
				h('tr', { className: 'obc-trn-row' },
					h('td', null, h('button', { type: 'button', className: 'obc-trn-name', 'aria-expanded': isOpen, onClick: () => setOpen(isOpen ? null : r.goal) }, r.phase ? lrnDot(r.phase, 20) : h('span', { className: 'obc-lrn-dot', 'aria-hidden': true }, '–'), h('span', null, r.name), h('span', { className: 'obc-muted', 'aria-hidden': true }, isOpen ? '▴' : '▾'))),
					h('td', { className: 'obc-small' }, r.block ? sprintf(__('Blok %d', 'online-basketball-coach'), r.block) : '—'),
					h('td', null, strip(r)),
					h('td', { className: 'obc-mono', style: { textAlign: 'right' } }, r.k || '–'),
					h('td', { className: 'obc-small' }, r.last ? spDate(r.last) : '—'),
					h('td', null, r.status !== 'none' ? h(Badge, { tone: st[0] }, st[1]) : h('span', { className: 'obc-muted' }, '—'))),
				isOpen && h('tr', { className: 'obc-trn-more' }, h('td', { colSpan: 6 },
					h('div', { style: { display: 'flex', flexDirection: 'column', gap: '6px' } },
						r.sessions.length ? h('ul', { className: 'obc-trn-hist' }, r.sessions.slice().reverse().map((x, n) => h('li', { key: x.training_id + '-' + n },
							h('a', { href: '#/trainingen/' + x.training_id, className: 'obc-mono obc-small' }, spDate(x.date)),
							h('span', null, x.manual ? h('span', { className: 'obc-muted' }, __('zelf toegevoegd', 'online-basketball-coach')) : x.parts.join(', ') || h('span', { className: 'obc-muted' }, x.title || __('Training', 'online-basketball-coach'))))))
							: h('span', { style: { color: 'var(--obc-warn)' } }, __('Nog in geen enkele gegeven training.', 'online-basketball-coach')),
						r.phase && h('div', null, h(Btn, { size: 'sm', onClick: () => trnOpenGoal(d.age, r) }, __('Oefeningen voor dit leerdoel', 'online-basketball-coach')))))));
		};
		const groups = d.themes.map((t) => ({ t, rows: shown.filter((r) => r.theme === t.code) })).filter((g) => g.rows.length);
		return h('div', { className: 'obc-stack' },
			bar, intro,
			h('div', { className: 'obc-trn-stats' },
				stat(started.length ? sprintf(__('Gepland in blok %s', 'online-basketball-coach'), started.join(', ')) : __('Gepland tot nu toe', 'online-basketball-coach'), plan.length ? sprintf(__('%1$d van %2$d', 'online-basketball-coach'), done, plan.length) : '–', h('span', { className: 'obc-trn-bar' }, h('span', { style: { width: pct + '%' } }))),
				stat(__('Aandacht nodig', 'online-basketball-coach'), nAttn, h('span', { className: 'obc-small obc-muted' }, __('nog niet of lang niet getraind', 'online-basketball-coach')), nAttn ? 'var(--obc-warn)' : null),
				stat(__('Trainingen gegeven', 'online-basketball-coach'), d.given, null),
				stat(__('Buiten de planning', 'online-basketball-coach'), nOut, h('span', { className: 'obc-small obc-muted' }, __('getraind, maar later of niet gepland', 'online-basketball-coach')))),
			!d.goals.some((g) => g.block) && h(Alert, { tone: 'info' }, __('Voor deze leeftijd staan nog geen leerdoelen op het planbord. Je ziet wel wat er getraind is.', 'online-basketball-coach')),
			h('div', { className: 'obc-trn-tools' },
				h('div', { className: 'obc-trn-filters' }, [['all', __('Alle', 'online-basketball-coach'), rows.length], ['attn', __('Aandacht nodig', 'online-basketball-coach'), nAttn], ['ok', __('Getraind', 'online-basketball-coach'), rows.filter(F.ok).length], ['out', __('Buiten de planning', 'online-basketball-coach'), nOut]].map(([k, l, n]) => h('button', { key: k, type: 'button', 'aria-pressed': filter === k, className: cx('obc-trn-filter', filter === k && 'is-on'), onClick: () => setFilter(k) }, l + ' ', h('span', { className: 'obc-mono' }, n)))),
				h('span', { className: 'obc-trn-legend obc-small obc-muted' }, h('span', null, h('i', { className: 'obc-trn-wk is-1' }), __('getraind', 'online-basketball-coach')), h('span', null, h('i', { className: 'obc-trn-wk is-plan' }), __('gepland blok', 'online-basketball-coach')), h('span', null, h('i', { className: 'obc-trn-wk is-now' }), __('deze week', 'online-basketball-coach')))),
			groups.length ? h('div', { className: 'obc-card obc-trn-wrap' }, h('table', { className: 'obc-trn' },
				h('thead', null, h('tr', null, h('th', { scope: 'col' }, __('Leerdoel', 'online-basketball-coach')), h('th', { scope: 'col' }, __('Gepland', 'online-basketball-coach')), h('th', { scope: 'col' }, __('Weken van het seizoen', 'online-basketball-coach')), h('th', { scope: 'col', style: { textAlign: 'right' } }, __('Keer', 'online-basketball-coach')), h('th', { scope: 'col' }, __('Laatst', 'online-basketball-coach')), h('th', { scope: 'col' }, __('Status', 'online-basketball-coach')))),
				groups.map((g) => h('tbody', { key: g.t.code }, h('tr', { className: 'obc-trn-theme' }, h('th', { colSpan: 6, scope: 'colgroup' }, g.t.name)), g.rows.map(row)))))
				: h(Empty, null, __('Geen leerdoelen in deze selectie.', 'online-basketball-coach')));
	}

	const EV_FLAGS = [
		['ex', __('Gezien in oefening', 'online-basketball-coach'), __('Oefening', 'online-basketball-coach')],
		['form', __('Gezien in spelvorm', 'online-basketball-coach'), __('Spelvorm', 'online-basketball-coach')],
		['match', __('Gezien in wedstrijd', 'online-basketball-coach'), __('Wedstrijd', 'online-basketball-coach')],
	];

	/** The trainer's evaluation per learning goal of a block: treated (from the trainings) and three ticks, plus extra time. */
	/** An example training (fase 7) as a table: part, minutes, exercise or text with the note. */
	function XtTable({ t, head, links }) {
		return h('table', { className: 'obc-rb__table obc-xt' },
			head && h('thead', null, h('tr', null, h('th', { colSpan: 3 }, head))),
			h('tbody', null, t.blocks.map((b, bi) => b.items.map((it, i) => h('tr', { key: bi + '-' + i, className: i === 0 ? 'obc-xt__first' : null },
				i === 0 && h('th', { scope: 'row', rowSpan: b.items.length, className: 'obc-xt__part' }, b.name),
				h('td', { className: 'obc-xt__min obc-mono' }, it.minutes + "'"),
				h('td', null,
					it.exercise_id ? (links ? h('a', { href: '#/oefeningen/' + it.exercise_id, className: 'obc-strong-link' }, it.title) : h('strong', null, it.title)) : it.title !== b.name && h('strong', null, it.title),
					!it.exercise_id && it.text && h('span', { className: 'obc-xt__text' }, (it.title !== b.name ? ' ' : '') + exPlain(it.text)),

					it.note && h('span', { className: 'obc-xt__note' }, it.note)))))));
	}
	const xtDay = (t) => [t.weekday ? intlName({ weekday: 'long' }, Date.UTC(2024, 0, t.weekday)) : null, t.from && t.to ? t.from + '–' + t.to : null, sprintf(__('%d min', 'online-basketball-coach'), t.minutes)].filter(Boolean).join(' · ');

	/** The example training of a block for a team: per training day one, taken over as a training with one click. */
	function SpExample({ ctx, team, block, mine }) {
		const [s] = useLoad(() => api(ctx.base + '/season-plan/team/' + team + '/voorbeeldtraining' + qs({ block })), [team, block]);
		const [day, setDay] = useState(0);
		const [open, setOpen] = useState(false);
		const d = s.data;
		if (!d || !d.trainings.length) return null;
		const t = d.trainings[Math.min(day, d.trainings.length - 1)];
		const take = () => { try { window.sessionStorage.setItem(TR_NEW, JSON.stringify({ team, date: t.date, blocks: t.blocks, title: t.title })); } catch (e) { /* private mode */ } go('trainingen'); };
		return h('section', { className: 'obc-xt-box' },
			h('div', { className: 'obc-xt-box__head' },
				h('button', { type: 'button', className: 'obc-linkbtn obc-xt-box__toggle', 'aria-expanded': open, onClick: () => setOpen(!open) }, (open ? '▾ ' : '▸ ') + __('Voorbeeldtraining voor dit blok', 'online-basketball-coach')),
				!open && h('span', { className: 'obc-muted obc-small' }, d.trainings.map(xtDay).join(' / '))),
			open && h(Fragment, null,
				h('p', { className: 'obc-muted obc-small', style: { margin: 0 } }, __('Een training die past bij jullie zaaltijd: een warming-up met een tikspel of bewegingsspel, een spelvorm, oefenen op het leerdoel, weer een spelvorm en afsluiten met een korte terugblik. Neem hem over en pas hem aan zoals je wilt.', 'online-basketball-coach')),
				d.trainings.length > 1 && h('div', { className: 'obc-seg', role: 'radiogroup', 'aria-label': __('Trainingsdag', 'online-basketball-coach') }, d.trainings.map((x, i) => h('button', { key: i, type: 'button', role: 'radio', 'aria-checked': i === day, className: cx('obc-seg__btn', i === day && 'is-active'), onClick: () => setDay(i) }, xtDay(x)))),
				h('p', { style: { margin: 0 } }, h('strong', null, t.goal.name), t.goal.role && h(Fragment, null, ' ', h(SpRole, { role: t.goal.role })), h('span', { className: 'obc-muted obc-small' }, ' · ' + sprintf(__('%d min', 'online-basketball-coach'), t.minutes))),
				h(XtTable, { t, links: true }),
				mine && d.can_take && h('div', null, h(Btn, { kind: 'primary', onClick: take }, t.date ? sprintf(__('Overnemen als training op %s', 'online-basketball-coach'), trDate(t.date)) : __('Overnemen als training', 'online-basketball-coach')))));
	}

	function SpEval({ goals, block, evals, treated, can, onSet, onRepeat }) {
		const [noteFor, setNoteFor] = useState(null);
		const [text, setText] = useState('');
		const seen = {};
		const list = goals.filter((g) => g.block === block && !seen[g.goal] && (seen[g.goal] = true));
		if (!list.length) return null;
		const ev = (g) => (evals || {})[block + ':' + g.goal] || {};
		const done = list.filter((g) => { const e = ev(g); return e.ex || e.form || e.match; }).length;
		const toggle = (g, k, label) => {
			const on = !!ev(g)[k];
			return h('button', { key: k, type: 'button', className: cx('obc-ev__tick', k === 'more' && 'obc-ev__tick--more', on && 'is-on'), 'aria-pressed': on, disabled: !can, onClick: () => onSet({ block, goal: g.goal, [k]: !on }), title: label }, h('span', { className: 'obc-ev__box', 'aria-hidden': true }, on ? '✓' : ''), label);
		};
		return h('section', { className: 'obc-ev' },
			h('div', { className: 'obc-ev__head' },
				h('h3', { className: 'obc-ev__title' }, sprintf(__('Blokevaluatie blok %d', 'online-basketball-coach'), block)),
				h('span', { className: 'obc-small obc-muted' }, sprintf(__('%1$d van %2$d leerdoelen gezien', 'online-basketball-coach'), done, list.length))),
			h('p', { className: 'obc-hint', style: { margin: 0 } }, __('Behandeld komt uit je gegeven trainingen. Vink aan waar je het de spelers zag doen. Heeft een leerdoel meer tijd nodig, zet het dan als Herhaling in het volgende blok.', 'online-basketball-coach')),
			h('ul', { className: 'obc-ev__list' }, list.map((g) => {
				const e = ev(g), n = (treated || {})[block + ':' + g.goal] || 0;
				return h('li', { key: g.goal, className: cx('obc-ev__row', e.more && 'is-more') },
					h('div', { className: 'obc-ev__goal' },
						h('strong', null, g.name), ' ', h(SpRole, { role: g.role, from: g.from }),
						h('span', { className: cx('obc-ev__treated', n ? 'is-yes' : 'is-no') }, n ? sprintf(n === 1 ? __('Behandeld in %d training', 'online-basketball-coach') : __('Behandeld in %d trainingen', 'online-basketball-coach'), n) : __('Nog niet behandeld in een training', 'online-basketball-coach'))),
					h('div', { className: 'obc-ev__ticks' }, EV_FLAGS.map(([k, , short]) => toggle(g, k, short)), toggle(g, 'more', __('Extra tijd nodig', 'online-basketball-coach')),
						e.more && onRepeat && h('button', { type: 'button', className: 'obc-linkbtn obc-small', disabled: !can, onClick: () => onRepeat(g.goal) }, __('Herhalen in het volgende blok', 'online-basketball-coach'))),
					noteFor === g.goal
						? h('div', { className: 'obc-ev__note' },
							h('textarea', { className: 'obc-input', rows: 2, maxLength: 400, value: text, onChange: (x) => setText(x.target.value), 'aria-label': sprintf(__('Opmerking bij %s', 'online-basketball-coach'), g.name), placeholder: __('Bijvoorbeeld: linkerhand nog zwak, in de wedstrijd nog niet gezien.', 'online-basketball-coach') }),
							h('div', { className: 'obc-inline' }, h(Btn, { size: 'sm', onClick: () => { onSet({ block, goal: g.goal, note: text }); setNoteFor(null); } }, __('Opslaan', 'online-basketball-coach')), h(Btn, { size: 'sm', kind: 'ghost', onClick: () => setNoteFor(null) }, __('Annuleren', 'online-basketball-coach'))))
						: (e.note || can) && h('div', { className: 'obc-ev__note' },
							e.note && h('span', { className: 'obc-small', style: { whiteSpace: 'pre-wrap' } }, e.note),
							can && h('button', { type: 'button', className: 'obc-linkbtn obc-small', onClick: () => { setText(e.note || ''); setNoteFor(g.goal); } }, e.note ? __('Opmerking wijzigen', 'online-basketball-coach') : __('Opmerking toevoegen', 'online-basketball-coach'))));
			})));
	}

	/** Technical committee: per team the share of the goals planned so far that was trained, per theme. */
	function SpTrainedClub({ ctx, onTeam }) {
		const [s] = useLoad(() => api(ctx.base + '/season-plan/trained/club' + qs({ season_id: ctx.seasonId || '' })), [ctx.clubId, ctx.seasonId]);
		const d = s.data;
		if (s.error) return h(ErrorNote, { error: s.error });
		if (!d) return h(Loading);
		if (!d.teams.length) return h(Empty, null, __('Er zijn in dit seizoen nog geen teams met een leeftijd uit de leerlijn.', 'online-basketball-coach'));
		const cell = (t, th) => {
			const v = t.themes[th.code];
			const cls = !v ? 'is-none' : v[1] === 0 ? 'is-open' : v[1] >= v[0] ? 'is-all' : 'is-part';
			const tip = th.name + ': ' + (!v ? __('nog niet gepland', 'online-basketball-coach') : sprintf(__('%1$d van %2$d geplande leerdoelen getraind', 'online-basketball-coach'), v[1], v[0]));
			return h('td', { key: th.code, style: { textAlign: 'center' } }, h('span', { className: 'obc-trn-cell ' + cls, title: tip, 'aria-label': tip }, v ? v[1] + '/' + v[0] : ''));
		};
		return h('div', { className: 'obc-stack' },
			h('p', { className: 'obc-hint', style: { margin: 0 } }, d.blocks.length ? sprintf(__('Per team: hoeveel van de leerdoelen uit blok %s al getraind zijn, in totaal en per thema.', 'online-basketball-coach'), d.blocks.join(', ')) : __('Het eerste blok is nog niet begonnen.', 'online-basketball-coach')),
			h('div', { className: 'obc-card obc-trn-wrap' }, h('table', { className: 'obc-trn obc-trn--club' },
				h('thead', null, h('tr', null, h('th', { scope: 'col' }, __('Team', 'online-basketball-coach')), h('th', { scope: 'col' }, __('Trainingen', 'online-basketball-coach')), h('th', { scope: 'col' }, __('Gepland → getraind', 'online-basketball-coach')), h('th', { scope: 'col' }, __('Open', 'online-basketball-coach')),
					d.themes.map((th) => h('th', { key: th.code, scope: 'col', title: th.name, className: 'obc-trn-th' }, h('span', null, th.name))))),
				h('tbody', null, d.teams.map((t) => {
					const pct = t.planned ? Math.round(t.trained / t.planned * 100) : null;
					const open = t.planned - t.trained;
					return h('tr', { key: t.id, className: 'obc-trn-row' },
						h('td', null, h('button', { type: 'button', className: 'obc-linkbtn', style: { fontWeight: 700, textAlign: 'left' }, onClick: () => onTeam(t.id) }, t.name), h('div', { className: 'obc-small obc-muted' }, [t.category, t.age].filter(Boolean).join(' · '))),
						h('td', { className: 'obc-mono' }, t.given),
						h('td', null, pct === null ? h('span', { className: 'obc-muted obc-small' }, t.any_plan ? __('nog niets gepland tot nu', 'online-basketball-coach') : __('geen leerdoelen gepland', 'online-basketball-coach')) : h('span', { style: { display: 'flex', alignItems: 'center', gap: '8px' } }, h('span', { className: 'obc-trn-bar', style: { flex: 1, minWidth: '80px' } }, h('span', { style: { width: pct + '%', background: pct < 60 ? 'var(--obc-accent)' : undefined } })), h('span', { className: 'obc-mono obc-small' }, pct + '%'))),
						h('td', null, pct === null ? '—' : h(Badge, { tone: open ? 'accent' : 'ok' }, open)),
						d.themes.map((th) => cell(t, th)));
				})))),
			h('div', { className: 'obc-trn-legend obc-small obc-muted' }, h('span', null, h('i', { className: 'obc-trn-cell is-all' }), __('alles getraind', 'online-basketball-coach')), h('span', null, h('i', { className: 'obc-trn-cell is-part' }), __('deels', 'online-basketball-coach')), h('span', null, h('i', { className: 'obc-trn-cell is-open' }), __('gepland, niet getraind', 'online-basketball-coach')), h('span', null, h('i', { className: 'obc-trn-cell is-none' }), __('nog niet gepland', 'online-basketball-coach'))));
	}

	/** Skill from the library in the reading view; also for trainers. */
	function SpSkill({ ctx, id, onClose, onOpen }) {
		const [s] = useLoad(() => api(ctx.base + '/season-plan/skills/' + id), [id]);
		if (s.error) return h(Dialog, { title: __('Vaardigheid', 'online-basketball-coach'), onClose }, h(ErrorNote, { error: s.error }));
		if (!s.data) return null;
		return h(SkillView, { item: s.data.item, onClose, onOpen, extra: h(SkillExercises, { ctx, skillId: s.data.item.id }) });
	}

	function SpWeeks({ d, edit, onToggle }) {
		const train = d.weeks.filter((w) => w.block).length, skip = d.weeks.filter((w) => w.skip).length;
		return h(Card, { title: __('Trainingsweken', 'online-basketball-coach'), aside: h('span', { className: 'obc-small obc-muted' }, sprintf(__('%1$d trainingsweken · %2$d vakantieweken', 'online-basketball-coach'), train, skip) + (edit ? ' · ' + __('klik op een week om hem als vakantie aan of uit te zetten', 'online-basketball-coach') : '')) },
			h('div', { style: { display: 'flex', gap: '3px', overflowX: 'auto', padding: '5px 5px 5px' } }, d.weeks.map((w) => {
				const t = w.block ? spTone(w.block) : null;
				return h('button', {
					key: w.monday, type: 'button', disabled: !edit, onClick: () => onToggle(w),
					title: spWeekLabel(w) + ' · ' + (w.skip ? __('vakantie', 'online-basketball-coach') : w.block ? sprintf(__('blok %1$d, week %2$d', 'online-basketball-coach'), w.block, w.n) : __('na het laatste blok', 'online-basketball-coach')),
					style: { flex: '1 0 22px', minWidth: '22px', height: '34px', border: 0, padding: 0, borderRadius: '4px', fontFamily: 'var(--obc-mono)', fontSize: '10.5px', cursor: edit ? 'pointer' : 'default', background: w.skip ? 'repeating-linear-gradient(135deg, #fff 0 3px, var(--obc-line) 3px 5px)' : t ? t[0] : 'var(--obc-paper)', color: t ? t[1] : 'var(--obc-muted)', outline: w.monday === d.today ? '3px solid var(--obc-accent)' : 'none', outlineOffset: '2px', fontWeight: w.monday === d.today ? 700 : 400, position: 'relative', zIndex: w.monday === d.today ? 1 : 0 },
				}, w.week);
			})),
			h('div', { style: { display: 'flex', gap: '16px', flexWrap: 'wrap', fontSize: '12.5px', color: 'var(--obc-ink-2)' } },
				d.blocks.map((b) => h('span', { key: b.no, style: { display: 'inline-flex', alignItems: 'center', gap: '6px' } }, h('i', { style: { width: '10px', height: '10px', borderRadius: '3px', background: spTone(b.no)[0], border: '1.5px solid ' + spTone(b.no)[1] } }), sprintf(__('Blok %d', 'online-basketball-coach'), b.no) + ' · ' + spRange(b))),
				h('span', { style: { display: 'inline-flex', alignItems: 'center', gap: '6px' } }, h('i', { style: { width: '10px', height: '10px', borderRadius: '3px', background: 'repeating-linear-gradient(135deg, #fff 0 3px, var(--obc-line-2) 3px 5px)', border: '1px solid var(--obc-line-2)' } }), __('Vakantie', 'online-basketball-coach')),
				h('span', { style: { display: 'inline-flex', alignItems: 'center', gap: '6px' } }, h('i', { style: { width: '10px', height: '10px', borderRadius: '3px', outline: '3px solid var(--obc-accent)', outlineOffset: '1px' } }), __('Deze week', 'online-basketball-coach'))));
	}

	/** The learning accent of a block: plain text, or formatted text from the editor (cleaned by the server). */
	const spFocus = (t, className) => (/<[a-z]/i.test(t)
		? h('div', { className: cx('obc-wiki obc-spfocus--rich', className), dangerouslySetInnerHTML: { __html: t } })
		: h('p', { className: cx('obc-spfocus--plain', className) }, t));

	function SpSettings({ d, busy, error, onSave, onClose }) {
		const pad = (list, n) => Array.from({ length: 8 }, (_, i) => list[i] || { theme: '', focus: '' }).slice(0, Math.max(8, n));
		const [f, setF] = useState({ start: d.settings.start, block_weeks: d.settings.block_weeks, blocks: d.settings.blocks, themes: pad(d.settings.themes, 8) });
		const set = (k, v) => setF(Object.assign({}, f, { [k]: v }));
		const setTheme = (i, k, v) => set('themes', f.themes.map((t, n) => (n === i ? Object.assign({}, t, { [k]: v }) : t)));
		const tpl = d.template_blocks || [];
		return h(Card, { title: __('Instellingen voor dit seizoen', 'online-basketball-coach'), aside: tpl.length > 0 ? h(Btn, { size: 'sm', onClick: () => setF(Object.assign({}, f, { blocks: tpl.length, block_weeks: tpl[0].weeks || f.block_weeks, themes: pad(tpl, 8) })) }, __('Blokken uit het sjabloon overnemen', 'online-basketball-coach')) : h('span', { className: 'obc-muted obc-small' }, __('Standaardblokken komen alleen uit een opleidingsplan dat op een sjabloon met blokindeling is gebaseerd (zoals het NBB Masterplan).', 'online-basketball-coach')) },
			h(FormGrid, { onSubmit: () => onSave({ start: f.start, block_weeks: +f.block_weeks, blocks: +f.blocks, themes: f.themes.slice(0, +f.blocks) }), onCancel: onClose, busy, error, submitLabel: __('Opslaan', 'online-basketball-coach') },
				h(Field, { label: __('Eerste trainingsweek', 'online-basketball-coach') }, h('input', { className: 'obc-input', type: 'date', value: f.start, min: d.season.start_at, max: d.season.end_at, onChange: (e) => set('start', e.target.value) })),
				h(Field, { label: __('Weken per blok', 'online-basketball-coach') }, h('input', { className: 'obc-input', type: 'number', min: 1, max: 20, value: f.block_weeks, onChange: (e) => set('block_weeks', e.target.value) })),
				h(Field, { label: __('Aantal blokken', 'online-basketball-coach') }, h('input', { className: 'obc-input', type: 'number', min: 1, max: 8, value: f.blocks, onChange: (e) => set('blocks', e.target.value) })),
				f.themes.slice(0, Math.max(1, Math.min(8, +f.blocks || 1))).map((t, i) => h('div', { key: i, className: 'obc-field obc-field--wide', style: { display: 'grid', gridTemplateColumns: 'minmax(160px, 1fr) minmax(220px, 2fr)', gap: '8px', alignItems: 'end' } },
					h(Field, { label: sprintf(__('Blok %d: thema', 'online-basketball-coach'), i + 1) }, h('input', { className: 'obc-input', maxLength: 120, value: t.theme, onChange: (e) => setTheme(i, 'theme', e.target.value) })),
					h(Field, { label: __('Leeraccent', 'online-basketball-coach') }, h('input', { className: 'obc-input', maxLength: 300, value: t.focus, onChange: (e) => setTheme(i, 'focus', e.target.value) })))),
				h('p', { className: 'obc-hint obc-field--wide' }, __('Vakantieweken zet je aan of uit door in de weekstrook op een week te klikken. Ze tellen niet mee; de blokken schuiven door.', 'online-basketball-coach'))));
	}

	function SpAdd({ lib, taken, onAdd }) {
		const rest = lib.filter((l) => taken.indexOf(l.id) < 0);
		if (!rest.length) return null;
		return h('select', { className: 'obc-input', value: '', onChange: (e) => e.target.value && onAdd(+e.target.value), 'aria-label': __('Vaardigheid toevoegen', 'online-basketball-coach'), style: { borderStyle: 'dashed', color: 'var(--obc-muted)', fontWeight: 600, fontSize: '13px' } },
			h('option', { value: '' }, __('+ Vaardigheid', 'online-basketball-coach')), rest.map((l) => h('option', { key: l.id, value: l.id }, l.title + (l.type ? ' · ' + l.type.name : ''))));
	}

	/** Learning goals of a block as links to their exercises in the Leerlijn. */
	/** Goals confirmed for a given training. */
	function LrnTrainedHere({ goals }) {
		return h('div', { style: { display: 'flex', flexDirection: 'column', gap: '6px' } },
			h('span', { className: 'obc-dialog__label' }, __('Getraind in deze training', 'online-basketball-coach')),
			goals.length ? h('ul', { style: { listStyle: 'none', margin: 0, padding: 0, display: 'flex', flexDirection: 'column', gap: '4px' } }, goals.map((g) => h('li', { key: g.goal, style: { display: 'flex', gap: '8px', alignItems: 'center', fontSize: '14px' } },
				g.phase && lrnDot(g.phase, 18), h('span', { style: { flex: 1 } }, g.name), g.manual && h('span', { className: 'obc-muted obc-small' }, __('zelf toegevoegd', 'online-basketball-coach')))))
				: h('span', { className: 'obc-muted obc-small' }, __('Geen leerdoelen bevestigd.', 'online-basketball-coach')));
	}

	/** Decorative court lines on the right of a block header (half court with the free throw circle). */
	const BlockCourt = () => h('svg', { className: 'obc-blockhead__court', viewBox: '0 0 260 140', 'aria-hidden': true, focusable: 'false' },
		h('g', { fill: 'none', stroke: 'currentColor', strokeWidth: 2 },
			h('path', { d: 'M250 -10V150' }), h('rect', { x: 150, y: 35, width: 100, height: 70 }),
			h('path', { d: 'M150 35a35 35 0 0 0 0 70' }), h('path', { d: 'M150 35a35 35 0 0 1 0 70', strokeDasharray: '6 6' }),
			h('path', { d: 'M250 -15A120 120 0 1 0 250 155' }), h('circle', { cx: 236, cy: 70, r: 9 })));

	const LRN_VIEWS = [['goals', __('Leerdoelen', 'online-basketball-coach')], ['skills', __('Met vaardigheden', 'online-basketball-coach')], ['phase', __('Per fase', 'online-basketball-coach')], ['pr', __('Per spelprincipe', 'online-basketball-coach')], ['ages', __('Alle leeftijden', 'online-basketball-coach')]];
	const LRN_PH_LOW = { A: __('aanleren', 'online-basketball-coach'), T: __('toepassen', 'online-basketball-coach'), V: __('verbeteren', 'online-basketball-coach') };
	const gcChevron = (up) => h('svg', { className: 'obc-gc__chev', viewBox: '0 0 16 16', width: 16, height: 16, 'aria-hidden': true }, h('path', { d: up ? 'M3.5 10.5 8 6l4.5 4.5' : 'M3.5 6 8 10.5 12.5 6', fill: 'none', stroke: 'currentColor', strokeWidth: 2, strokeLinecap: 'round', strokeLinejoin: 'round' }));

	function GcSkill({ skill: k, dim, accent }) {
		const [open, setOpen] = useState(false);
		const id = useRef('obc-gc-sk-' + Math.random().toString(36).slice(2, 9)).current;
		const has = !!(k.desc || k.teach || k.club_add);
		return h('li', { className: cx('obc-gc__skill', dim && 'is-dim', accent && 'is-accent') },
			h('div', { className: 'obc-gc__row' },
				h('span', { className: cx('obc-gc__skname', k.archived && 'obc-muted'), title: k.archived ? __('Gearchiveerd: staat niet meer in de leerlijn', 'online-basketball-coach') : undefined }, k.name),
				h('span', { className: 'obc-gc__meta' },
					k.phase && h('span', { className: 'obc-gc__ph obc-gc__ph--' + k.phase, title: LRN_PHD[k.phase] }, LRN_PH[k.phase]),
					has && h('button', { type: 'button', className: 'obc-gc__uitleg', 'aria-expanded': open, 'aria-controls': id, onClick: () => setOpen(!open) }, __('Uitleg', 'online-basketball-coach'), gcChevron(open)))),
			has && h('div', { id, className: 'obc-gc__text', hidden: !open }, open && h(LrnSkillText, { skill: k })));
	}


	/**
	 * The goals of a block as cards (season plan of a team, a training): closed at first, number, name and the count per
	 * phase; the name and the arrow open the card. "Oefeningen" goes to the goal in the leerlijn, also when the card is
	 * closed. In the season plan the trainer can pick an accent per goal for this block.
	 */
	function LrnGoalLinks({ goals, age, title, block, accents, onAccent }) {
		const [opened, setOpened] = useState({});
		const base = useRef('obc-gc-' + Math.random().toString(36).slice(2, 9)).current;
		const accOf = (g) => (accents || {})[block + ':' + g.goal] || null;
		const mixed = (g) => new Set((g.skills || []).map((k) => k.phase).filter(Boolean)).size > 1;
		const toExercises = (g) => go(lrnHash(LRN_AGES.indexOf(age) >= 0 ? age : null, g.goal));
		const summary = (g) => {
			const c = lrnMixOf(g.skills || []);
			const parts = ['A', 'T', 'V'].filter((p) => c[p]).map((p) => c[p] + ' ' + LRN_PH_LOW[p]);
			if (!parts.length && g.phase) parts.push(LRN_PH_LOW[g.phase]);
			return parts.join(' · ');
		};
		return h('section', { className: 'obc-gc' },
			h('h3', { className: 'obc-gc__title' }, title || __('Leerdoelen in dit blok', 'online-basketball-coach')),
			h('ul', { className: 'obc-gc__list' }, goals.map((g, n) => {
				const key = g.id || g.goal;
				const open = !!opened[key];
				const pid = base + '-' + n;
				const toggle = () => setOpened(Object.assign({}, opened, { [key]: !open }));
				const acc = accOf(g);
				const showAcc = block && mixed(g) && (onAccent || acc);
				return h('li', { key, className: cx('obc-gc__card', open && 'is-open') },
					h('div', { className: 'obc-gc__head' },
						h('span', { className: 'obc-gc__num', 'aria-hidden': true }, String(n + 1).padStart(2, '0')),
						h('div', { className: 'obc-gc__main' },
							h('button', { type: 'button', className: 'obc-gc__name', 'aria-expanded': open, 'aria-controls': pid, onClick: toggle }, g.name),
							(g.role || (!open && summary(g)) || (!open && acc)) && h('span', { className: 'obc-gc__sum' },
								g.role && h(SpRole, { role: g.role, from: g.from }),
								!open && summary(g),
								!open && acc && h('span', { className: 'obc-gc__accnote' }, sprintf(__('nadruk: %s', 'online-basketball-coach'), LRN_PH_LOW[acc])))),
						h('button', { type: 'button', className: 'obc-gc__ex', onClick: () => toExercises(g) }, __('Oefeningen', 'online-basketball-coach'), h('span', { 'aria-hidden': true }, ' →')),
						h('button', { type: 'button', className: 'obc-gc__toggle', 'aria-expanded': open, 'aria-controls': pid, 'aria-label': sprintf(open ? __('%s dichtklappen', 'online-basketball-coach') : __('%s openklappen', 'online-basketball-coach'), g.name), onClick: toggle }, gcChevron(open))),
					h('div', { id: pid, className: 'obc-gc__body', hidden: !open },
						g.look && h('p', { className: 'obc-gc__look' }, h('strong', null, __('Waar let je op?', 'online-basketball-coach') + ' '), g.look),
						showAcc && h('div', { className: 'obc-gc__acc' },
							h('span', { className: 'obc-gc__acclabel', id: pid + '-acc' }, __('Nadruk in dit blok', 'online-basketball-coach')),
							onAccent
								? h('div', { className: 'obc-gc__seg', role: 'radiogroup', 'aria-labelledby': pid + '-acc' }, [null, 'A', 'T', 'V'].filter((p) => !p || g.skills.some((k) => k.phase === p)).map((p) => h('button', {
									key: p || '0', type: 'button', role: 'radio', 'aria-checked': acc === p, className: cx('obc-gc__segbtn', acc === p && 'is-on'),
									title: p ? LRN_PHD[p] : __('Alle vaardigheden even zwaar', 'online-basketball-coach'), onClick: () => acc !== p && onAccent(g.goal, p),
								}, p ? LRN_PH[p] : __('Geen', 'online-basketball-coach'))))
								: h('strong', { className: 'obc-gc__accval' }, LRN_PH[acc])),
						(g.skills || []).length > 0
							? h('ul', { className: 'obc-gc__skills' }, g.skills.map((k) => h(GcSkill, { key: k.code, skill: k, dim: !!acc && k.phase !== acc, accent: !!acc && k.phase === acc })))
							: h('p', { className: 'obc-gc__none' }, g.phase ? sprintf(__('Fase bij %1$s: %2$s.', 'online-basketball-coach'), age || '', LRN_PH[g.phase]) : __('Bij deze leeftijd horen geen vaardigheden van de leerlijn bij dit leerdoel.', 'online-basketball-coach'))));
			})));
	}

	function SpAddGoal({ lib, taken, onAdd }) {
		const rest = (lib || []).filter((l) => taken.indexOf(l.goal) < 0);
		if (!rest.length) return null;
		return h('select', { className: 'obc-input', value: '', onChange: (e) => e.target.value && onAdd(e.target.value), 'aria-label': __('Leerdoel toevoegen', 'online-basketball-coach'), style: { borderStyle: 'dashed', color: 'var(--obc-muted)', fontWeight: 600, fontSize: '13px' } },
			h('option', { value: '' }, __('+ Leerdoel', 'online-basketball-coach')), rest.map((l) => h('option', { key: l.goal, value: l.goal }, l.name + ' · ' + LRN_PH[l.phase])));
	}

	/**
	 * The four game moments of a block (fase 4 of the runbook evaluation): per moment the game principles the goals of
	 * the block work on, the goals with what the trainer looks for in a game, and one coaching question.
	 * m = { moments: [{ moment, principles, goals, question }], all: [principles for every moment] }.
	 */
	const SP_MOMENT_CLASS = { 'Aanval': 'att', 'Transitie naar aanval': 'tatt', 'Verdediging': 'def', 'Transitie naar verdediging': 'tdef' };
	function SpMoments({ m, title, intro }) {
		if (!m || !(m.moments || []).some((x) => x.goals.length)) return null;
		return h('section', { className: 'obc-spm' },
			h('h3', { className: 'obc-spm__title' }, title || __('Wat wil je spelers zien doen?', 'online-basketball-coach')),
			intro !== false && h('p', { className: 'obc-spm__intro obc-muted obc-small' }, __('Per spelmoment: de spelprincipes waar de leerdoelen van dit blok aan werken, waar je in de wedstrijd op let en een vraag om het gedrag te herkennen.', 'online-basketball-coach')),
			h('div', { className: 'obc-spm__grid' }, m.moments.map((x) => h('div', { key: x.moment, className: cx('obc-spm__row', 'obc-spm__row--' + (SP_MOMENT_CLASS[x.moment] || 'att'), !x.goals.length && 'is-empty') },
				h('div', { className: 'obc-spm__moment' }, __(x.moment)),
				!x.goals.length
					? h('div', { className: 'obc-spm__body obc-muted obc-small' }, __('Geen leerdoel van dit blok. Laat het terugkomen in de spelvormen.', 'online-basketball-coach'))
					: h('div', { className: 'obc-spm__body' },
						x.principles.length > 0 && h('div', { className: 'obc-spm__prs' }, x.principles.map((p) => h('span', { key: p.id, className: 'obc-spm__pr' }, p.name))),
						h('ul', { className: 'obc-spm__goals' }, x.goals.map((g) => h('li', { key: g.goal }, h('strong', null, g.name), g.look ? h('span', null, ' – ' + g.look) : null))),
						(x.more || []).length > 0 && h('p', { className: 'obc-spm__more obc-muted obc-small' }, sprintf(__('Ook in dit spelmoment: %s', 'online-basketball-coach'), x.more.join(', '))),
						x.question && h('p', { className: 'obc-spm__q' }, h('span', null, __('Coachvraag', 'online-basketball-coach')), ' ', x.question))))),
			(m.all || []).length > 0 && h('p', { className: 'obc-spm__all obc-small' }, h('strong', null, __('In elk spelmoment: ', 'online-basketball-coach')), m.all.map((p) => p.name).join(', ')));
	}

	/**
	 * What a planned learning goal is in a block (fase 3 of the runbook evaluation): Accent (extra time in this block),
	 * Doorlopend (comes back in every later block) or Herhaling (an earlier goal brought back on purpose). Empty: a
	 * goal of the block. "from": a doorlopend goal of an earlier block.
	 */
	const SP_ROLES = ['accent', 'doorlopend', 'herhaling'];
	const SP_ROLE = { accent: __('Accent', 'online-basketball-coach'), doorlopend: __('Doorlopend', 'online-basketball-coach'), herhaling: __('Herhaling', 'online-basketball-coach') };
	const SP_ROLE_HELP = {
		accent: __('Krijgt in dit blok extra tijd.', 'online-basketball-coach'),
		doorlopend: __('Komt vanaf dit blok in elk volgend blok terug.', 'online-basketball-coach'),
		herhaling: __('Een eerder leerdoel dat in dit blok gericht terugkomt.', 'online-basketball-coach'),
	};
	function SpRole({ role, from, edit, name, onChange }) {
		if (edit && !from) {
			return h('select', {
				className: cx('obc-sprole obc-sprole--pick', role && 'obc-sprole--' + role), value: role || '', onClick: (e) => e.stopPropagation(),
				onChange: (e) => onChange(e.target.value), 'aria-label': sprintf(__('Wat is %s in dit blok?', 'online-basketball-coach'), name), title: role ? SP_ROLE_HELP[role] : __('Leerdoel van dit blok', 'online-basketball-coach'),
			}, h('option', { value: '' }, __('Leerdoel', 'online-basketball-coach')), SP_ROLES.map((r) => h('option', { key: r, value: r }, SP_ROLE[r])));
		}
		if (!role) return null;
		return h('span', { className: 'obc-sprole obc-sprole--' + role, title: from ? sprintf(__('Doorlopend vanaf blok %d: komt in elk volgend blok terug.', 'online-basketball-coach'), from) : SP_ROLE_HELP[role] },
			SP_ROLE[role] + (from ? ' · ' + sprintf(__('uit blok %d', 'online-basketball-coach'), from) : ''));
	}

	/** What Accent, Doorlopend and Herhaling mean, in one line under the weeks of the season plan. */
	function SpRoleLegend() {
		return h('p', { className: 'obc-sprole-legend obc-small' }, SP_ROLES.map((r) => h('span', { key: r }, h(SpRole, { role: r }), ' ' + SP_ROLE_HELP[r])));
	}

	/** "Keuze": a planned skill of the library that is a choice or extra depth for the team (planning with the library). */
	function SpChoice({ on, edit, name, onToggle }) {
		if (!edit) return on ? h('span', { className: 'obc-spchoice is-on', title: __('Kennismaking, keuze of verdieping: geen vast doel van deze leeftijd. De trainer kiest of het bij het team past.', 'online-basketball-coach') }, __('keuze', 'online-basketball-coach')) : null;
		return h('button', {
			type: 'button', className: cx('obc-spchoice', on && 'is-on'), 'aria-pressed': !!on, onClick: (e) => { e.stopPropagation(); onToggle(); },
			title: on ? __('Kennismaking, keuze of verdieping. Klik om er een vast doel van te maken.', 'online-basketball-coach') : __('Vast doel van deze leeftijd. Klik om er een kennismaking, keuze of verdieping van te maken.', 'online-basketball-coach'),
			'aria-label': sprintf(on ? __('%s is een keuze; maak er een vast doel van', 'online-basketball-coach') : __('%s is een vast doel; maak er een keuze van', 'online-basketball-coach'), name),
		}, __('keuze', 'online-basketball-coach'));
	}

	/** The tip for the trainers of an age in a block. Read-only, or a field the TC fills in (saved when leaving it). */
	function SpTip({ value, edit, onSave, label, placeholder }) {
		const [text, setText] = useState(value || '');
		const [state, setState] = useState(null);
		useEffect(() => { setText(value || ''); }, [value]);
		if (!edit) return value ? h('div', { className: 'obc-sptip' }, h('strong', null, __('Aanwijzing', 'online-basketball-coach')), h('span', null, value)) : null;
		const save = () => { if (text === (value || '')) return; setState('busy'); Promise.resolve(onSave(text)).then(() => setState(null), () => setState('err')); };
		return h('label', { className: 'obc-sptip is-edit' },
			h('strong', null, label || __('Aanwijzing', 'online-basketball-coach')),
			h('textarea', { className: 'obc-input obc-input--sm', rows: 2, maxLength: 600, value: text, placeholder: placeholder || __('Bijvoorbeeld: speel 3-tegen-3 en laat de rebounder vooruitkijken.', 'online-basketball-coach'), onChange: (e) => { setText(e.target.value); setState(null); }, onBlur: save }),
			state === 'busy' && h('span', { className: 'obc-small obc-muted' }, __('Opslaan…', 'online-basketball-coach')),
			state === 'err' && h('span', { className: 'obc-small', style: { color: 'var(--obc-err)' } }, __('Niet opgeslagen. Probeer het opnieuw.', 'online-basketball-coach')));
	}

	/** Basisplanning from the Masterplan: preview per age category and block, then fill the board for the chosen ones. */
	function SpBasis({ ctx, seasonId, categoryId, onClose, onDone }) {
		const [s] = useLoad(() => api(ctx.base + '/season-plan/basis' + qs({ season_id: seasonId })), [ctx.clubId, seasonId]);
		const [picked, setPicked] = useState(null);
		const [view, setView] = useState(null);
		const [busy, setBusy] = useState(false);
		const [err, setErr] = useState(null);
		if (s.error) return h(ErrorNote, { error: s.error });
		if (!s.data) return h(Loading);
		const d = s.data;
		const sel = picked || d.categories.filter((c) => c.planned === 0 && c.new > 0).map((c) => c.id);
		const cur = d.categories.find((c) => c.id === view) || d.categories.find((c) => c.id === categoryId) || d.categories[0];
		const toggle = (id) => setPicked(sel.indexOf(id) >= 0 ? sel.filter((x) => x !== id) : sel.concat([id]));
		const apply = () => { setBusy(true); setErr(null); api(ctx.base + '/season-plan/basis', { method: 'POST', data: { season_id: seasonId, category_ids: sel, category_id: cur ? cur.id : null } }).then((r) => { setBusy(false); onDone(r); }, (e) => { setBusy(false); setErr(e); }); };
		return h(Card, { title: __('Basisplanning per leeftijd', 'online-basketball-coach'), aside: h(Btn, { size: 'sm', kind: 'ghost', onClick: onClose }, __('Sluiten', 'online-basketball-coach')) },
			h('div', { className: 'obc-stack' },
				h('p', { className: 'obc-hint', style: { margin: 0 } }, __('Per leeftijdscategorie de vaardigheden van onlinebasketballcoach.nl die in die leeftijd beginnen, verdeeld over de vier blokken; in U20, U22 en Senioren een herhaling van belangrijke vaardigheden. Heb je het Masterplan geladen, dan komen de spelprincipes en technieken van het Masterplan erbij. Een nieuwe omgeving krijgt deze planning al; je past hem op het planbord aan. Vaardigheden die al op het planbord van die leeftijd staan, blijven waar ze staan; wat nog niet in je bibliotheek staat, wordt eerst toegevoegd.', 'online-basketball-coach')),
				h('div', { style: { display: 'flex', flexWrap: 'wrap', gap: '8px 16px' } }, d.categories.map((c) => h('label', { key: c.id, className: 'obc-check', style: { alignItems: 'center' } },
					h('input', { type: 'checkbox', checked: sel.indexOf(c.id) >= 0, disabled: busy || !c.new, onChange: () => toggle(c.id) }),
					h('span', null, h('strong', null, c.name), ' ', h('span', { className: 'obc-muted obc-small' }, c.new ? plural(c.new, __('%d nieuw', 'online-basketball-coach'), __('%d nieuw', 'online-basketball-coach')) : __('alles staat er al', 'online-basketball-coach'), c.planned ? ' · ' + sprintf(__('%d al gepland', 'online-basketball-coach'), c.planned) : ''))))),
				cur && h('div', { style: { display: 'flex', gap: '6px', flexWrap: 'wrap', alignItems: 'center' } }, h('span', { className: 'obc-small obc-muted' }, __('Bekijk:', 'online-basketball-coach')), d.categories.map((c) => h(Btn, { key: c.id, size: 'sm', kind: c.id === cur.id ? 'primary' : 'secondary', onClick: () => setView(c.id) }, c.code))),
				cur && h('div', { style: { display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(220px, 1fr))', gridAutoRows: 'auto auto', gap: '12px', alignItems: 'start' } }, cur.blocks.map((items, i) => {
					const t = spTone(i + 1); const th = d.themes[i] || {};
					return h('section', { key: i, style: { border: '1px solid var(--obc-line)', borderRadius: 'var(--obc-radius)', overflow: 'hidden', background: 'var(--obc-surface)', display: 'grid', gridRow: 'span 2', gridTemplateRows: 'subgrid', rowGap: 0, alignSelf: 'stretch' } },
						h('div', { style: { background: t[0], borderBottom: '2px solid ' + t[1], padding: '10px 12px', display: 'flex', flexDirection: 'column', justifyContent: 'flex-end' } }, h('strong', { style: { color: t[1] } }, sprintf(__('Blok %d', 'online-basketball-coach'), i + 1)), th.theme && h('div', { style: { fontWeight: 700, fontSize: '13.5px' } }, th.theme)),
						h('ul', { style: { listStyle: 'none', margin: 0, padding: '8px 10px', display: 'flex', flexDirection: 'column', gap: '4px' } },
							items.length ? items.map((x) => h('li', { key: x.title, style: { display: 'flex', alignItems: 'center', gap: '7px', fontSize: '13px', opacity: x.on_board ? 0.55 : 1 } },
								spDot(x.type), h('span', { style: { flex: 1, fontWeight: x.bank ? 500 : 650 } }, x.title),
								x.on_board ? h('span', { className: 'obc-muted', style: { fontSize: '11px' } }, __('staat er al', 'online-basketball-coach')) : !x.in_library ? h('span', { className: 'obc-muted', style: { fontSize: '11px' } }, __('+ bibliotheek', 'online-basketball-coach')) : null))
								: h('li', { className: 'obc-muted obc-small' }, __('Niets nieuws: verdiepen en herhalen.', 'online-basketball-coach'))));
				})),
				cur && CFG.nbb && h('p', { className: 'obc-small obc-muted', style: { margin: 0 } }, __('Vet: spelprincipes en technieken uit het Masterplan. Normaal: uit de vaardighedenbank.', 'online-basketball-coach')),
				h(ErrorNote, { error: err, onClose: () => setErr(null) }),
				h('div', { className: 'obc-form__actions', style: { display: 'flex', gap: '10px' } },
					h(Btn, { kind: 'primary', disabled: busy || !sel.length, onClick: apply }, busy ? __('Invullen…', 'online-basketball-coach') : sel.length === 1 ? __('Invullen voor 1 leeftijdscategorie', 'online-basketball-coach') : sprintf(__('Invullen voor %d leeftijdscategorieën', 'online-basketball-coach'), sel.length)),
					h(Btn, { onClick: onClose, disabled: busy }, __('Annuleren', 'online-basketball-coach')))));
	}

	const HO_STATUS = { match: __('Wedstrijd', 'online-basketball-coach'), form: __('Spelvorm', 'online-basketball-coach'), ex: __('Oefening', 'online-basketball-coach'), treated: __('Behandeld', 'online-basketball-coach'), open: __('Nog open', 'online-basketball-coach'), later: __('Later', 'online-basketball-coach') };
	const HO_HELP = { match: __('Gezien in een wedstrijd', 'online-basketball-coach'), form: __('Gezien in een spelvorm', 'online-basketball-coach'), ex: __('Gezien in een oefening', 'online-basketball-coach'), treated: __('Behandeld in een training, nog niet gezien', 'online-basketball-coach'), open: __('Nog niet behandeld', 'online-basketball-coach'), later: __('Het blok is nog niet begonnen', 'online-basketball-coach') };
	const hoMark = (g) => h('span', { className: 'obc-ho__st is-' + g.status, title: HO_HELP[g.status] + (g.more ? ' · ' + __('extra tijd nodig', 'online-basketball-coach') : '') }, HO_STATUS[g.status], g.more ? ' !' : '');

	/**
	 * Handover of a team (fase 9): per pillar the goals of the season and how far the team got, what is still open, what
	 * is new in the next age, and the texts of the trainer (Mentaal sterk, Basketbal toegewijd, points for the next
	 * trainer). The trainer edits the texts on the sheet (not printed) and prints it on A4.
	 */
	function HandoverPrint({ ctx, teamId, onClose }) {
		const [s, , setS] = useLoad(() => api(ctx.base + '/season-plan/team/' + teamId + '/overdracht'), [teamId]);
		const [texts, setTexts] = useState(null);
		const [err, setErr] = useState(null);
		const [saved, setSaved] = useState(null);
		useEffect(() => { if (s.data && texts === null) setTexts(s.data.texts); }, [s.data]);
		useEffect(() => {
			const key = (e) => { if (e.key === 'Escape' && e.target.tagName !== 'TEXTAREA') onClose(); };
			document.addEventListener('keydown', key);
			return () => { document.removeEventListener('keydown', key); document.body.classList.remove('obc-print-ex', 'obc-print-one'); };
		}, []);
		const d = s.data;
		const doPrint = () => {
			printPage({ title: [__('Overdracht', 'online-basketball-coach'), d && d.team.name, d && d.season && d.season.name].filter(Boolean).join(' '), classes: ['obc-print-ex', 'obc-print-one'], margin: '0 0 9mm 0' });
		};
		const save = (k) => {
			if (!d || !texts || texts[k] === d.texts[k]) return;
			setSaved('busy');
			api(ctx.base + '/season-plan/team/' + teamId + '/overdracht', { method: 'PUT', data: { [k]: texts[k] } }).then((r) => { setS(r); setSaved('ok'); setErr(null); }, (e) => { setErr(e); setSaved(null); });
		};
		const club = ctx.club || {};
		const field = (k, label, hint) => h('section', { key: k, className: 'obc-ho__text' },
			h('h2', null, label),
			d.can_edit && h('textarea', { className: 'obc-input obc-rb__noprint', rows: 3, maxLength: 2000, value: (texts || {})[k] || '', placeholder: hint, onChange: (e) => { setTexts(Object.assign({}, texts, { [k]: e.target.value })); setSaved(null); }, onBlur: () => save(k), 'aria-label': label }),
			(texts || {})[k] ? h('p', { className: d.can_edit ? 'obc-ho__printonly' : '' }, texts[k]) : h('div', { className: cx('obc-rb__lines', d.can_edit && 'obc-ho__printonly') }, [0, 1, 2].map((i) => h('div', { key: i }))));
		const bar = h('div', { className: 'obc-exprint__bar' },
			h('strong', { style: { flex: 1 } }, __('Overdracht (A4)', 'online-basketball-coach')),
			saved && h('span', { className: 'obc-muted obc-small' }, saved === 'busy' ? __('Opslaan…', 'online-basketball-coach') : __('Opgeslagen', 'online-basketball-coach')),
			h(Btn, { onClick: onClose }, __('Sluiten', 'online-basketball-coach')),
			h(Btn, { kind: 'primary', onClick: doPrint, disabled: !d }, __('Afdrukken of PDF opslaan', 'online-basketball-coach')));
		const view = h('div', { className: 'obc-exprint' }, bar,
			!d ? h('div', { className: 'obc-exprint__sheet' }, s.error ? h(ErrorNote, { error: s.error }) : h(Loading)) :
			h('article', { className: 'obc-exprint__sheet obc-ho' },
				h(ErrorNote, { error: err, onClose: () => setErr(null) }),
				h('header', { className: 'obc-mc__head' },
					h('span', { className: 'obc-mc__club' }, printLogo(club), club.name),
					h('span', { className: 'obc-mc__kick' }, [d.team.name, d.season && d.season.name, d.age].filter(Boolean).join(' · '))),
				h('h1', { className: 'obc-mc__title' }, d.next ? sprintf(__('Overdracht van %1$s naar %2$s', 'online-basketball-coach'), d.team.name, d.next) : sprintf(__('Overdracht van %s', 'online-basketball-coach'), d.team.name)),
				h('p', { className: 'obc-muted obc-small' }, __('Voor de volgende trainer: hoever het team kwam met de leerdoelen van dit seizoen (uit de blokevaluaties en de gegeven trainingen) en waar je op moet letten.', 'online-basketball-coach')),
				d.pillars.filter((p) => p.goals.length).map((p) => h('section', { key: p.key, className: 'obc-ho__pillar' },
					h('h2', null, p.name),
					h('table', { className: 'obc-rb__table obc-ho__tbl' },
						h('thead', null, h('tr', null, h('th', null, __('Leerdoel', 'online-basketball-coach')), h('th', { style: { width: '54px' } }, __('Blok', 'online-basketball-coach')), h('th', { style: { width: '84px' } }, __('Trainingen', 'online-basketball-coach')), h('th', { style: { width: '110px' } }, __('Hoever', 'online-basketball-coach')), h('th', null, __('Opmerking', 'online-basketball-coach')))),
						h('tbody', null, p.goals.map((g) => h('tr', { key: g.goal },
							h('td', null, g.name), h('td', null, g.blocks.join(', ')), h('td', null, g.treated || '—'), h('td', null, hoMark(g)), h('td', { className: 'obc-small' }, g.notes.join(' · ')))))))),
				h('p', { className: 'obc-rb__legend' }, Object.keys(HO_STATUS).map((k) => h('span', { key: k }, hoMark({ status: k }), ' ' + HO_HELP[k])), h('span', null, '! ' + __('extra tijd nodig', 'online-basketball-coach'))),
				h('section', { className: 'obc-ho__text' }, h('h2', null, __('Nog open of extra tijd nodig', 'online-basketball-coach')),
					d.open.length ? h('p', null, d.open.map((g, i) => h('span', { key: g.goal }, i > 0 && ' · ', g.name, g.more && h('strong', null, ' (' + __('extra tijd nodig', 'online-basketball-coach') + ')')))) : h('p', { className: 'obc-muted' }, __('Geen: alle leerdoelen uit de blokken tot nu zijn behandeld.', 'online-basketball-coach'))),
				d.next && d.new.length > 0 && h('section', { className: 'obc-ho__text' }, h('h2', null, sprintf(__('Nieuw in %s', 'online-basketball-coach'), d.next)), h('p', null, d.new.map((g) => g.name).join(' · '))),
				field('mentaal', __('Mentaal sterk', 'online-basketball-coach'), __('Bijvoorbeeld: hoe gaan de spelers om met fouten en tegenslag?', 'online-basketball-coach')),
				field('toegewijd', __('Basketbal toegewijd', 'online-basketball-coach'), __('Bijvoorbeeld: inzet, plezier, op tijd, helpen elkaar.', 'online-basketball-coach')),
				field('note', __('Aandachtspunten voor de volgende trainer', 'online-basketball-coach'), __('Wat moet de volgende trainer weten over dit team?', 'online-basketball-coach')),
				d.by && h('p', { className: 'obc-muted obc-small' }, sprintf(__('Ingevuld door %s', 'online-basketball-coach'), d.by))));
		return wp.element.createPortal ? wp.element.createPortal(h('div', { className: 'obc-app obc-rb-portal' }, view), document.body) : view;
	}

	/**
	 * Match card for the coach (fase 5 of the runbook evaluation): one A4 for a block, to take to the game. Before the
	 * game (at most two points of attention: the accents of the block), during the game, time-out and afterwards, with
	 * per game moment what to look for and the coaching question. goals: the goals of the block (role, look);
	 * moments: Moments::per_block() of that block.
	 */
	const MC_STEPS = [
		[__('Vooraf', 'online-basketball-coach'), __('Kies maximaal twee aandachtspunten. Vraag spelers wat ze willen proberen en hoe ze elkaar kunnen helpen.', 'online-basketball-coach')],
		[__('Tijdens het spel', 'online-basketball-coach'), __('Geef korte aanwijzingen. Benoem een goede keuze ook als de speler mist. Kijk of de spelers zelfstandig beslissen.', 'online-basketball-coach')],
		[__('Time-out', 'online-basketball-coach'), __('Vraag wat er gebeurt, waar ruimte ligt en hoe spelers elkaar kunnen helpen. Laat ze één oplossing kiezen.', 'online-basketball-coach')],
		[__('Na afloop', 'online-basketball-coach'), __('Vraag wat goed ging, wat spelers geleerd hebben en wat ze volgende week willen oefenen.', 'online-basketball-coach')],
	];
	function mcFocus(goals) {
		const rank = { accent: 0, herhaling: 1, '': 2, doorlopend: 3 };
		const own = (goals || []).filter((g) => !g.from);
		return own.slice().sort((a, b) => (rank[a.role || ''] ?? 2) - (rank[b.role || ''] ?? 2)).slice(0, 2);
	}
	/**
	 * Coach card (fase 5b): what the coach does in every training at this age, how to teach a skill (an example from
	 * the goals of the block: Voordoen from its teaching steps, Observeren from "Waar let de trainer op?", Bijsturen and
	 * the coaching question) and the five goals in the player's words for the block. texts: CoachCard::texts(age).
	 */
	const CC_ROWS = [['techniek', __('Techniek', 'online-basketball-coach')], ['spelinzicht', __('Spelinzicht', 'online-basketball-coach')], ['bewegen', __('Bewegen', 'online-basketball-coach')], ['zelfvertrouwen', __('Zelfvertrouwen', 'online-basketball-coach')], ['samenspel', __('Samenspel', 'online-basketball-coach')]];
	const CC_PILLARS = [['wedstrijdbewust', __('Wedstrijdbewust', 'online-basketball-coach')], ['technicus', __('Vaardige technicus', 'online-basketball-coach')], ['fysiek', __('Fysiek robuust', 'online-basketball-coach')], ['mentaal', __('Mentaal sterk', 'online-basketball-coach')], ['toegewijd', __('Basketbal toegewijd', 'online-basketball-coach')]];
	const rbLines = (t) => {
		if (!t) return [];
		let x = String(t);
		if (/</.test(x)) { const d = document.createElement('div'); d.innerHTML = x.replace(/<\/(p|li|div|h\d)>|<br\s*\/?>/gi, '\n'); x = d.textContent || ''; }
		return x.split('\n').map((l) => l.replace(/^\s*[-•*]\s*/, '').trim()).filter(Boolean);
	};
	function ccExample(goals, moments) {
		const rank = { accent: 0, herhaling: 1, '': 2, doorlopend: 3 };
		const own = (goals || []).filter((g) => !g.from).slice().sort((a, b) => (rank[a.role || ''] ?? 2) - (rank[b.role || ''] ?? 2));
		const pr = { A: 0, T: 1, V: 2 };
		for (const g of own) {
			const sk = (g.skills || []).filter((k) => rbLines(k.teach).length).sort((a, b) => (pr[a.phase] ?? 3) - (pr[b.phase] ?? 3))[0];
			if (!sk) continue;
			const ms = (moments && moments.moments) || [];
			const m = ms.find((x) => (x.goals || []).some((y) => y.goal === g.goal)) || ms.find((x) => x.question);
			return { goal: g, skill: sk, steps: rbLines(sk.teach).slice(0, 4), question: m ? m.question : '' };
		}
		return null;
	}
	function CoachCardBody({ age, block, goals, moments, texts }) {
		const t = texts || {};
		const ex = ccExample(goals, moments);
		const own = (goals || []).filter((g) => !g.from);
		const carried = (goals || []).filter((g) => g.from);
		const bn = block ? block.no : 1;
		const ik = (k) => { const l = (t.ik || {})[k] || []; for (let i = Math.min(3, bn - 1); i >= 0; i--) if (l[i]) return l[i]; return ''; };
		return h(Fragment, null,
			h('h1', { className: 'obc-cc__title' }, sprintf(__('Coachkaart %s', 'online-basketball-coach'), age)),
			t.intro && h('p', { className: 'obc-cc__intro' }, t.intro),
			(t.wel || t.niet) && h('div', { className: 'obc-cc__dodont' },
				t.wel && h('div', { className: 'is-do' }, h('b', null, sprintf(__('Wel bij %s', 'online-basketball-coach'), age)), t.wel),
				t.niet && h('div', { className: 'is-dont' }, h('b', null, sprintf(__('Nog niet bij %s', 'online-basketball-coach'), age)), t.niet)),
			h('h2', null, __('Iedere training: wat doet de coach?', 'online-basketball-coach')),
			h('table', { className: 'obc-cc__rows' }, h('tbody', null, CC_ROWS.filter(([k]) => (t.rows || {})[k]).map(([k, l]) => h('tr', { key: k, className: 'is-' + k }, h('th', null, l), h('td', null, t.rows[k]))))),
			ex && h(Fragment, null,
				h('h2', null, __('Zo leer je een vaardigheid aan · voorbeeld uit dit blok', 'online-basketball-coach')),
				h('div', { className: 'obc-cc__ex' },
					h('p', { className: 'obc-cc__exhead' }, h('strong', null, ex.skill.name), ' · ', sprintf(__('leerdoel %s', 'online-basketball-coach'), ex.goal.name), ex.skill.phase ? ' · ' + sprintf(__('%1$s bij %2$s', 'online-basketball-coach'), LRN_PH[ex.skill.phase], age) : '', ex.goal.role ? ' ' : '', ex.goal.role && h(SpRole, { role: ex.goal.role })),
					h('table', { className: 'obc-cc__steps' }, h('tbody', null,
						h('tr', null, h('th', null, __('Voordoen', 'online-basketball-coach')), h('td', null, h('ul', null, ex.steps.map((l, i) => h('li', { key: i }, l))))),
						ex.goal.look && h('tr', null, h('th', null, __('Observeren', 'online-basketball-coach')), h('td', null, ex.goal.look)),
						t.bijsturen && h('tr', null, h('th', null, __('Bijsturen', 'online-basketball-coach')), h('td', null, t.bijsturen)))),
					ex.question && h('div', { className: 'obc-ec__q' }, h('span', null, __('Coachvraag', 'online-basketball-coach')), h('p', null, ex.question)))),
			CC_PILLARS.some(([k]) => ik(k)) && h(Fragment, null,
				h('h2', null, sprintf(__('Vijf doelen in de woorden van de speler · blok %d', 'online-basketball-coach'), bn)),
				h('div', { className: 'obc-cc__ik' }, CC_PILLARS.filter(([k]) => ik(k)).map(([k, l]) => h('div', { key: k, className: 'is-' + k }, h('b', null, l), ik(k))))),
			own.length + carried.length > 0 && h(Fragment, null,
				h('h2', null, __('Leerdoelen van dit blok', 'online-basketball-coach')),
				h('div', { className: 'obc-cc__goals' }, own.concat(carried).map((g) => h('span', { key: g.goal, className: cx('obc-cc__goal', g.role === 'accent' && 'is-accent') }, g.name, g.from ? ' · ' + __('doorlopend', 'online-basketball-coach') : g.role ? ' · ' + (SP_ROLE[g.role] || g.role).toLowerCase() : '')))));
	}
	function CoachCardPrint({ club, who, season, age, block, goals, moments, texts, onClose }) {
		useEffect(() => {
			const key = (e) => { if (e.key === 'Escape') onClose(); };
			document.addEventListener('keydown', key);
			return () => { document.removeEventListener('keydown', key); document.body.classList.remove('obc-print-ex', 'obc-print-one'); };
		}, []);
		const doPrint = () => {
			printPage({ title: [__('Coachkaart', 'online-basketball-coach'), who, block ? sprintf(__('blok %d', 'online-basketball-coach'), block.no) : ''].filter(Boolean).join(' '), classes: ['obc-print-ex', 'obc-print-one'], margin: '0', numbers: false });
		};
		const now = new Date(); const today = intlName({ day: 'numeric', month: 'long', year: 'numeric' }, now.getFullYear() + '-' + pad2(now.getMonth() + 1) + '-' + pad2(now.getDate()) + 'T12:00:00Z');
		const view = h('div', { className: 'obc-exprint' },
			h('div', { className: 'obc-exprint__bar' },
				h('strong', { style: { flex: 1 } }, __('Coachkaart (1 A4)', 'online-basketball-coach')),
				h(Btn, { onClick: onClose }, __('Sluiten', 'online-basketball-coach')),
				h(Btn, { kind: 'primary', onClick: doPrint }, __('Afdrukken of PDF opslaan', 'online-basketball-coach'))),
			h('article', { className: 'obc-exprint__sheet obc-mc obc-cc' },
				h('header', { className: 'obc-mc__head' },
					h('span', { className: 'obc-mc__club' }, printLogo(club), club && club.name),
					h('span', { className: 'obc-mc__kick' }, [__('Coachkaart', 'online-basketball-coach'), who, block && sprintf(__('Blok %d', 'online-basketball-coach'), block.no), season].filter(Boolean).join(' · '))),
				h(CoachCardBody, { age, block, goals, moments, texts }),
				h('footer', { className: 'obc-mc__foot' }, h('span', null, club && club.name), h('span', null, sprintf(__('Coachkaart · versie %s', 'online-basketball-coach'), today)))));
		return wp.element.createPortal ? wp.element.createPortal(h('div', { className: 'obc-app obc-rb-portal' }, view), document.body) : view;
	}

	function MatchCardPrint({ club, who, season, block, goals, moments, onClose }) {
		useEffect(() => {
			const key = (e) => { if (e.key === 'Escape') onClose(); };
			document.addEventListener('keydown', key);
			return () => { document.removeEventListener('keydown', key); document.body.classList.remove('obc-print-ex', 'obc-print-one'); };
		}, []);
		const doPrint = () => {
			printPage({ title: [__('Wedstrijdkaart', 'online-basketball-coach'), who, block ? sprintf(__('blok %d', 'online-basketball-coach'), block.no) : ''].filter(Boolean).join(' '), classes: ['obc-print-ex', 'obc-print-one'], margin: '0', numbers: false });
		};
		const focus = mcFocus(goals);
		const ms = ((moments || {}).moments || []).filter((m) => m.goals.length || m.question);
		const now = new Date(); const today = intlName({ day: 'numeric', month: 'long', year: 'numeric' }, now.getFullYear() + '-' + pad2(now.getMonth() + 1) + '-' + pad2(now.getDate()) + 'T12:00:00Z');
		const lines = (n) => h('div', { className: 'obc-mc__lines' }, Array.from({ length: n }, (_, i) => h('div', { key: i })));
		const view = h('div', { className: 'obc-exprint' },
			h('div', { className: 'obc-exprint__bar' },
				h('strong', { style: { flex: 1 } }, __('Wedstrijdkaart (1 A4)', 'online-basketball-coach')),
				h(Btn, { onClick: onClose }, __('Sluiten', 'online-basketball-coach')),
				h(Btn, { kind: 'primary', onClick: doPrint }, __('Afdrukken of PDF opslaan', 'online-basketball-coach'))),
			h('article', { className: 'obc-exprint__sheet obc-mc' },
				h('header', { className: 'obc-mc__head' },
					h('span', { className: 'obc-mc__club' }, printLogo(club), club && club.name),
					h('span', { className: 'obc-mc__kick' }, [who, season, block && sprintf(__('Blok %d', 'online-basketball-coach'), block.no), block && block.theme].filter(Boolean).join(' · '))),
				h('h1', { className: 'obc-mc__title' }, __('Wedstrijdkaart voor de coach', 'online-basketball-coach')),
				h('div', { className: 'obc-mc__meta' }, h('span', null, __('Wedstrijd:', 'online-basketball-coach')), h('span', { className: 'obc-mc__fill' }), h('span', null, __('Datum:', 'online-basketball-coach')), h('span', { className: 'obc-mc__fill obc-mc__fill--sm' })),
				h('section', { className: 'obc-mc__focus' },
					h('h2', null, __('Onze aandachtspunten vandaag', 'online-basketball-coach')),
					h('ul', null,
						focus.map((g) => h('li', { key: g.goal }, h('span', { className: 'obc-mc__box' }), h('div', null, h('strong', null, g.name), g.role && ' ', g.role && h(SpRole, { role: g.role }), g.look && h('div', { className: 'obc-mc__look' }, g.look)))),
						focus.length < 2 && h('li', null, h('span', { className: 'obc-mc__box' }), h('span', { className: 'obc-mc__fill' })))),
				h('table', { className: 'obc-mc__steps' },
					h('thead', null, h('tr', null, h('th', null, __('Moment', 'online-basketball-coach')), h('th', null, __('Wat doet de coach?', 'online-basketball-coach')))),
					h('tbody', null, MC_STEPS.map(([k, v]) => h('tr', { key: k }, h('th', null, k), h('td', null, v))))),
				ms.length > 0 && h('section', { className: 'obc-mc__moments' },
					h('h2', null, __('Waar let je op? En wat vraag je in de time-out?', 'online-basketball-coach')),
					h('table', null, h('tbody', null, ms.map((m) => {
						const g = m.goals[0];
						return h('tr', { key: m.moment, className: 'obc-spm__row--' + (SP_MOMENT_CLASS[m.moment] || 'att') },
							h('th', null, __(m.moment)),
							h('td', null, g ? h(Fragment, null, h('strong', null, g.name), g.look ? ' – ' + g.look : '') : h('span', { className: 'obc-muted' }, __('Laat het terugkomen in het spel.', 'online-basketball-coach'))),
							h('td', { className: 'obc-mc__q' }, m.question || ''));
					})))),
				h('section', { className: 'obc-mc__after' },
					h('h2', null, __('Na afloop', 'online-basketball-coach')),
					h('div', { className: 'obc-mc__cols' },
						[__('Wat ging goed?', 'online-basketball-coach'), __('Wat hebben we geleerd?', 'online-basketball-coach'), __('Wat oefenen we volgende week?', 'online-basketball-coach')].map((q) => h('div', { key: q }, h('strong', null, q), lines(3))))),
				h('section', { className: 'obc-mc__notes' }, h('h2', null, __('Notities tijdens de wedstrijd', 'online-basketball-coach')), h('div', { className: 'obc-mc__notelines' })),
				h('footer', { className: 'obc-mc__foot' }, h('span', null, club && club.name), h('span', null, sprintf(__('Versie %s', 'online-basketball-coach'), today)))));
		return wp.element.createPortal ? wp.element.createPortal(h('div', { className: 'obc-app obc-rb-portal' }, view), document.body) : view;
	}

	function SeasonPlanBoard({ ctx }) {
		const [cat, setCat] = useState(null);
		const [s, , setS] = useLoad(() => api(ctx.base + '/season-plan' + qs({ season_id: ctx.seasonId || '', category_id: cat || '' })), [ctx.clubId, ctx.seasonId, cat]);
		const [last, setLast] = useState(null);
		const [err, setErr] = useState(null);
		const [note, setNote] = useState(null);
		const [busy, setBusy] = useState(false);
		const [settings, setSettings] = useState(false);
		const [basis, setBasis] = useState(false);
		const [drag, setDrag] = useState(null);
		const [over, setOver] = useState(null);
		const [q, setQ] = useState('');
		const [type, setType] = useState(null);
		const [open, setOpen] = useState(null);
		const [mode, setMode] = useState(null);
		const [theme, setTheme] = useState(null);
		useEffect(() => { if (s.data) setLast(s.data); }, [s.data]);
		const d = s.data || last;
		if (s.error && !d) return h(ErrorNote, { error: s.error });
		if (!d) return h(Loading);
		const call = (path, method, data) => { setBusy(true); return api(ctx.base + '/season-plan' + path, { method, data }).then((r) => { setBusy(false); setErr(null); setS(r); setLast(r); setNote(r.notice || null); return r; }, (e) => { setBusy(false); setErr(e); throw e; }); };
		const base = { season_id: d.season.id, category_id: d.category_id };
		const edit = d.can_edit && !busy;
		// With the leerlijn the board plans learning goals; the skills of the library stay available as the other view.
		const gm = !!d.leerlijn && (mode || 'goals') === 'goals';
		const items = gm ? d.goals : d.items;
		const kOf = (i) => (gm ? i.goal : i.skill_id);
		const where = {}; items.forEach((i) => { (where[kOf(i)] = where[kOf(i)] || []).push(i.block); });
		const themeName = (c) => ((d.themes || []).find((t) => t.code === c) || {}).name || '';
		const toGoal = (g) => { go(lrnHash(d.age, g.goal)); };
		const itemPath = gm ? '/goals' : '/items';
		const end = () => { setDrag(null); setOver(null); };
		const start = (x, title) => (e) => { e.dataTransfer.effectAllowed = 'move'; try { e.dataTransfer.setData('text/plain', title); } catch (er) { /* old browsers */ } setDrag(x); };
		const dropOn = (block, pos) => {
			const x = drag; end(); if (!x || !d.can_edit) return;
			if (x.kind === 'lib') call(itemPath, 'POST', Object.assign({}, base, gm ? { goal: x.goal } : { skill_id: x.skill_id }, { block })).catch(() => {});
			else if (x.block !== block || pos != null) call(itemPath + '/' + x.id, 'PATCH', pos != null ? { block, position: pos } : { block }).catch(() => {});
		};
		const toggleWeek = (w) => d.can_edit && call('/settings', 'PUT', Object.assign({}, base, { skip: w.skip ? d.settings.skip.filter((x) => x !== w.monday) : d.settings.skip.concat([w.monday]) })).catch(() => {});
		const chip = (it, list) => h('div', {
			key: it.id, draggable: edit, onDragStart: start({ kind: 'item', id: it.id, block: it.block }, it.title || it.name), onDragEnd: end,
			onDragOver: edit && drag ? (e) => e.preventDefault() : undefined,
			onDrop: edit ? (e) => { e.preventDefault(); e.stopPropagation(); const rest = list.filter((x) => !(drag && drag.kind === 'item' && x.id === drag.id)); dropOn(it.block, Math.max(0, rest.findIndex((x) => x.id === it.id))); } : undefined,
			style: { display: 'flex', alignItems: 'center', gap: '8px', border: '1px solid var(--obc-line)', borderRadius: '8px', padding: '6px 6px 6px 9px', background: 'var(--obc-surface)', cursor: edit ? 'grab' : 'default', opacity: drag && drag.kind === 'item' && drag.id === it.id ? 0.4 : 1 },
		},
			gm ? (it.phase ? lrnDot(it.phase) : null) : spDot(it.type),
			gm ? h('div', { style: { flex: 1, minWidth: 0, display: 'flex', flexDirection: 'column', alignItems: 'flex-start', gap: '4px' } }, h('button', { type: 'button', className: 'obc-linkbtn obc-skilllink', onClick: () => toGoal(it), title: __('Oefeningen bij dit leerdoel', 'online-basketball-coach'), style: { width: '100%', minWidth: 0, textAlign: 'left', display: 'flex', flexDirection: 'column' } },
				h('span', { className: 'obc-skilllink__name' }, it.name),
				h('span', { className: 'obc-muted', style: { fontSize: '11.5px' } }, [themeName(it.theme), it.phase && LRN_PH[it.phase]].filter(Boolean).join(' · ') + ((where[it.goal] || []).length > 1 ? ' · ' + sprintf(__('ook in blok %s', 'online-basketball-coach'), where[it.goal].filter((n) => n !== it.block).join(', ')) : ''))),
				h(SpRole, { role: it.role, edit, name: it.name, onChange: (v) => call(itemPath + '/' + it.id, 'PATCH', { role: v }).catch(() => {}) }))
			: h('button', { type: 'button', className: 'obc-linkbtn obc-skilllink', onClick: () => setOpen(it.skill_id), style: { flex: 1, minWidth: 0, textAlign: 'left', display: 'flex', flexDirection: 'column' } },
				h('span', { className: 'obc-skilllink__name' }, it.title),
				it.type && h('span', { className: 'obc-muted', style: { fontSize: '11.5px' } }, it.type.name + ((where[it.skill_id] || []).length > 1 ? ' · ' + sprintf(__('ook in blok %s', 'online-basketball-coach'), where[it.skill_id].filter((n) => n !== it.block).join(', ')) : ''))),
			edit && h('button', { type: 'button', className: 'obc-iconbtn', 'aria-label': sprintf(__('%1$s uit blok %2$d halen', 'online-basketball-coach'), it.title || it.name, it.block), onClick: () => call(itemPath + '/' + it.id, 'DELETE').catch(() => {}) }, '×'));
		const carriedIn = (no) => (d.carried || []).filter((c) => c.block === no);
		const col = (b) => {
			const t = spTone(b.no); const list = items.filter((i) => i.block === b.no); const hot = drag && over === b.no;
			return h('section', {
				key: b.no, 'aria-label': sprintf(__('Blok %d', 'online-basketball-coach'), b.no),
				onDragOver: edit && drag ? (e) => { e.preventDefault(); if (over !== b.no) setOver(b.no); } : undefined,
				onDrop: edit ? (e) => { e.preventDefault(); dropOn(b.no, null); } : undefined,
				// Two rows of the board's grid (subgrid): the headers of blocks next to each other get the same height.
				style: { background: 'var(--obc-surface)', border: '1px solid var(--obc-line)', borderRadius: 'var(--obc-radius)', display: 'grid', gridRow: 'span 2', gridTemplateRows: 'subgrid', rowGap: 0, alignSelf: 'stretch', overflow: 'hidden', minWidth: 0, outline: hot ? '2px solid var(--obc-accent)' : 'none', outlineOffset: '1px' },
			},
				h('div', { style: { background: t[0], borderBottom: '2px solid ' + t[1], padding: '12px 14px', display: 'flex', flexDirection: 'column', justifyContent: 'flex-end', gap: '4px' } },
					h('div', { style: { display: 'flex', justifyContent: 'space-between', alignItems: 'baseline', gap: '8px' } }, h('strong', { style: { fontSize: '18px', color: t[1] } }, sprintf(__('Blok %d', 'online-basketball-coach'), b.no)), h('span', { className: 'obc-small', style: { color: 'var(--obc-ink-2)' } }, spRange(b))),
					b.theme && h('div', { style: { fontWeight: 700, fontSize: '14px' } }, b.theme),
					b.focus && h('div', { className: 'obc-small', style: { color: 'var(--obc-ink-2)', lineHeight: 1.4 } }, b.focus),
					b.weeks < d.settings.block_weeks && h('div', { className: 'obc-small', style: { color: 'var(--obc-warn)' } }, b.weeks ? sprintf(__('%d weken: het seizoen eindigt eerder', 'online-basketball-coach'), b.weeks) : __('Valt na het einde van het seizoen', 'online-basketball-coach'))),
				h('div', { style: { padding: '10px', display: 'flex', flexDirection: 'column', gap: '6px', flex: 1, minHeight: '90px' } },
					list.map((it) => chip(it, list)),
					!list.length && h('span', { className: 'obc-muted obc-small', style: { padding: '6px 2px' } }, gm ? (d.can_edit ? __('Sleep leerdoelen hierheen.', 'online-basketball-coach') : __('Nog geen leerdoelen.', 'online-basketball-coach')) : d.can_edit ? __('Sleep vaardigheden hierheen.', 'online-basketball-coach') : __('Nog geen vaardigheden.', 'online-basketball-coach')),
					gm && carriedIn(b.no).length > 0 && h('div', { className: 'obc-spcol__carry' },
						h('span', { className: 'obc-spcol__carryh' }, __('Doorlopend uit eerdere blokken', 'online-basketball-coach')),
						carriedIn(b.no).map((c) => h('button', { key: c.goal, type: 'button', className: 'obc-linkbtn obc-spcol__carryi', onClick: () => toGoal(c), title: sprintf(__('Doorlopend vanaf blok %d: komt in elk volgend blok terug.', 'online-basketball-coach'), c.from) },
							c.name, h('span', { className: 'obc-muted' }, ' · ' + sprintf(__('uit blok %d', 'online-basketball-coach'), c.from))))),
					edit && (gm ? h(SpAddGoal, { lib: d.goal_lib, taken: list.map((i) => i.goal), onAdd: (code) => call('/goals', 'POST', Object.assign({}, base, { goal: code, block: b.no })).catch(() => {}) })
						: h(SpAdd, { lib: d.library, taken: list.map((i) => i.skill_id), onAdd: (sid) => call('/items', 'POST', Object.assign({}, base, { skill_id: sid, block: b.no })).catch(() => {}) }))));
		};
		const goalRows = gm ? d.goal_lib.filter((g) => (!theme || g.theme === theme) && (!q || g.name.toLowerCase().indexOf(q.toLowerCase()) >= 0)) : [];
		const goalLib = gm && d.can_edit && h('div', { style: { flex: '1 1 260px', maxWidth: '100%', position: 'sticky', top: '76px' } },
			h(Card, { title: d.age ? sprintf(__('Leerdoelen %s', 'online-basketball-coach'), d.age) : __('Leerdoelen', 'online-basketball-coach'), pad: false },
				h('div', { style: { padding: '12px 14px', display: 'flex', flexDirection: 'column', gap: '10px' } },
					h('input', { className: 'obc-input', type: 'search', value: q, onChange: (e) => setQ(e.target.value), placeholder: __('Zoek een leerdoel', 'online-basketball-coach'), 'aria-label': __('Zoek een leerdoel', 'online-basketball-coach') }),
					h('div', { style: { display: 'flex', flexWrap: 'wrap', gap: '5px' } }, [null].concat((d.themes || []).filter((t) => d.goal_lib.some((g) => g.theme === t.code))).map((t) => h('button', { key: t ? t.code : 'all', type: 'button', onClick: () => setTheme(t ? t.code : null), style: spPill(t ? theme === t.code : !theme) }, t ? t.name : __('Alle', 'online-basketball-coach')))),
					h('span', { className: 'obc-small obc-muted' }, d.age ? __('Sleep naar een blok. Oranje: nog in geen enkel blok.', 'online-basketball-coach') : __('Deze leeftijdscategorie hoort niet bij de leerlijn (U10 tot en met U20, U22 en senioren volgen U20).', 'online-basketball-coach')),
					h('div', { style: { display: 'flex', flexDirection: 'column', gap: '2px', maxHeight: '60vh', overflowY: 'auto' } },
						goalRows.map((g) => h('div', { key: g.goal, draggable: true, onDragStart: start({ kind: 'lib', goal: g.goal }, g.name), onDragEnd: end, style: { display: 'flex', alignItems: 'center', gap: '8px', padding: '6px 8px', borderRadius: '7px', cursor: 'grab', background: where[g.goal] ? 'transparent' : 'var(--obc-accent-soft)' } },
							lrnDot(g.phase),
							h('span', { style: { flex: 1, minWidth: 0, fontSize: '14px' } }, g.name),
							h('span', { className: 'obc-muted', style: { fontSize: '11px', whiteSpace: 'nowrap' } }, where[g.goal] ? sprintf(__('blok %s', 'online-basketball-coach'), where[g.goal].join(', ')) : __('nog niet', 'online-basketball-coach'))))))));
		const libRows = d.library.filter((l) => (!type || (l.type && l.type.id === type)) && (!q || l.title.toLowerCase().indexOf(q.toLowerCase()) >= 0));
		const lib = d.can_edit && h('div', { style: { flex: '1 1 260px', maxWidth: '100%', position: 'sticky', top: '76px' } },
			h(Card, { title: __('Bibliotheek', 'online-basketball-coach'), pad: false },
				h('div', { style: { padding: '12px 14px', display: 'flex', flexDirection: 'column', gap: '10px' } },
					h('input', { className: 'obc-input', type: 'search', value: q, onChange: (e) => setQ(e.target.value), placeholder: __('Zoek een vaardigheid', 'online-basketball-coach'), 'aria-label': __('Zoek een vaardigheid', 'online-basketball-coach') }),
					d.types.length > 0 && h('div', { style: { display: 'flex', flexWrap: 'wrap', gap: '5px' } }, [null].concat(d.types).map((t) => h('button', { key: t ? t.id : 'all', type: 'button', onClick: () => setType(t ? t.id : null), style: spPill(t ? type === t.id : !type) }, t && spDot(t), t ? t.name : __('Alle', 'online-basketball-coach')))),
					h('span', { className: 'obc-small obc-muted' }, d.library.length ? __('Sleep naar een blok. Oranje: nog in geen enkel blok.', 'online-basketball-coach') : __('De bibliotheek is leeg. Voeg vaardigheden toe bij Opleidingsplan.', 'online-basketball-coach')),
					h('div', { style: { display: 'flex', flexDirection: 'column', gap: '2px', maxHeight: '60vh', overflowY: 'auto' } },
						libRows.map((l) => h('div', { key: l.id, draggable: true, onDragStart: start({ kind: 'lib', skill_id: l.id }, l.title), onDragEnd: end, style: { display: 'flex', alignItems: 'center', gap: '8px', padding: '6px 8px', borderRadius: '7px', cursor: 'grab', background: where[l.id] ? 'transparent' : 'var(--obc-accent-soft)' } },
							spDot(l.type),
							h('button', { type: 'button', className: 'obc-linkbtn obc-skilllink', onClick: () => setOpen(l.id), style: { flex: 1, minWidth: 0, textAlign: 'left' } }, h('span', { className: 'obc-skilllink__name' }, l.title)),
							h('span', { className: 'obc-muted', style: { fontSize: '11px', whiteSpace: 'nowrap' } }, where[l.id] ? sprintf(__('blok %s', 'online-basketball-coach'), where[l.id].join(', ')) : __('nog niet', 'online-basketball-coach')))),
						d.library.length > 0 && !libRows.length && h('span', { className: 'obc-muted obc-small' }, __('Geen vaardigheden gevonden.', 'online-basketball-coach'))))));
		const others = d.categories.filter((c) => c.id !== d.category_id && c.planned > 0 && !gm);
		const curCat = d.categories.find((c) => c.id === d.category_id);
		return h(Fragment, null,
			h('div', { className: 'obc-toolbar' },
				h('div', { className: 'obc-filters' },
					h('select', { className: 'obc-input', value: d.category_id || '', onChange: (e) => setCat(+e.target.value || null), 'aria-label': __('Leeftijdscategorie', 'online-basketball-coach') },
						d.categories.map((c) => h('option', { key: c.id, value: c.id }, c.name + (c.teams ? ' · ' + plural(c.teams, __('%d team', 'online-basketball-coach'), __('%d teams', 'online-basketball-coach')) : '') + (gm ? (c.goals ? ' · ' + plural(c.goals, __('%d leerdoel', 'online-basketball-coach'), __('%d leerdoelen', 'online-basketball-coach')) : '') : (c.planned ? ' · ' + plural(c.planned, __('%d vaardigheid', 'online-basketball-coach'), __('%d vaardigheden', 'online-basketball-coach')) : ''))))),
					d.leerlijn && h('div', { role: 'group', 'aria-label': __('Weergave', 'online-basketball-coach'), className: 'obc-seg' }, [['goals', __('Leerdoelen', 'online-basketball-coach')], ['skills', __('Vaardigheden', 'online-basketball-coach')]].map(([k, l]) => h('button', { key: k, type: 'button', 'aria-pressed': (gm ? 'goals' : 'skills') === k, className: cx('obc-seg__btn', (gm ? 'goals' : 'skills') === k && 'is-active'), onClick: () => { setMode(k); setQ(''); } }, l))),
					d.can_edit && others.length > 0 && h('select', { className: 'obc-input', value: '', disabled: busy, onChange: (e) => { const from = d.categories.find((c) => c.id === +e.target.value); if (from && window.confirm(sprintf(__('De planning van %1$s toevoegen aan %2$s? Wat er al staat blijft staan.', 'online-basketball-coach'), from.name, curCat ? curCat.name : ''))) call('/copy', 'POST', Object.assign({}, base, { from_category_id: from.id })).catch(() => {}); }, 'aria-label': __('Overnemen van', 'online-basketball-coach') },
						h('option', { value: '' }, __('Overnemen van…', 'online-basketball-coach')), others.map((c) => h('option', { key: c.id, value: c.id }, c.name)))),
				h('div', { className: 'obc-actions' },
					d.pdf_url ? h('a', { className: 'obc-btn obc-btn--secondary', href: d.pdf_url, target: '_blank', rel: 'noopener' }, __('Pdf', 'online-basketball-coach')) : CFG.demo && demoPdf(__('Pdf', 'online-basketball-coach')),
					gm ? (d.can_edit && d.age && !d.goals.length && h(Btn, { disabled: busy, onClick: () => call('/goals/basis', 'POST', base).catch(() => {}) }, __('Leerdoelen inplannen', 'online-basketball-coach')))
						: d.has_basis && h(Btn, { onClick: () => { setBasis(!basis); setSettings(false); } }, __('Basisplanning per leeftijd', 'online-basketball-coach')),
					d.can_edit && h(Btn, { onClick: () => setSettings(!settings) }, settings ? __('Instellingen sluiten', 'online-basketball-coach') : __('Instellingen', 'online-basketball-coach')))),
			h(ErrorNote, { error: err, onClose: () => setErr(null) }),
			note && h(Alert, { tone: 'ok', onClose: () => setNote(null) }, note),
			basis && h(SpBasis, { ctx, seasonId: d.season.id, categoryId: d.category_id, onClose: () => setBasis(false), onDone: (r) => { setBasis(false); setS(r); setLast(r); setNote(r.notice || null); if (r.category_id) setCat(r.category_id); } }),
			settings && h(SpSettings, { d, busy, error: null, onSave: (f) => call('/settings', 'PUT', Object.assign({}, base, f)).then(() => setSettings(false), () => {}), onClose: () => setSettings(false) }),
			h(SpWeeks, { d, edit, onToggle: toggleWeek }),
			gm && d.categories.length > 0 && h(SpRoleLegend, null),
			!d.categories.length
				? h(Empty, null, __('Leg eerst leeftijdscategorieën vast onder Instellingen.', 'online-basketball-coach'))
				: h('div', { style: { display: 'flex', gap: '16px', alignItems: 'flex-start', flexWrap: 'wrap' } },
					h('div', { style: { flex: '999 1 640px', minWidth: 0, display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(210px, 1fr))', gridAutoRows: 'auto auto', gap: '12px', alignItems: 'start' } }, d.blocks.map(col)),
					gm ? goalLib : lib),
			open && h(SpSkill, { key: open, ctx, id: open, onClose: () => setOpen(null), onOpen: setOpen }));
	}

	function SpNote({ week, value, can, onSave }) {
		const [text, setText] = useState(value || '');
		const [state, setState] = useState(null);
		const save = () => { if (text === (value || '')) return; setState('busy'); onSave(text).then(() => setState('ok'), () => setState('err')); };
		return h('div', { style: { display: 'flex', flexDirection: 'column', gap: '6px' } },
			h('label', { className: 'obc-field__label', htmlFor: 'sp-note' }, sprintf(__('Notitie bij week %d', 'online-basketball-coach'), week.week), h('span', { className: 'obc-muted', style: { fontWeight: 400 } }, ' · ' + __('alleen voor jou', 'online-basketball-coach'))),
			can ? h('textarea', { id: 'sp-note', className: 'obc-input', rows: 3, maxLength: 4000, value: text, onChange: (e) => { setText(e.target.value); setState(null); }, onBlur: save, placeholder: __('Wat heb je gedaan, wat ging goed, wat neem je mee naar volgende week?', 'online-basketball-coach') })
				: h('p', { style: { margin: 0, whiteSpace: 'pre-wrap' } }, value || h('span', { className: 'obc-muted' }, __('Geen notitie.', 'online-basketball-coach'))),
			state && h('span', { className: 'obc-small', style: { color: state === 'err' ? 'var(--obc-err)' : 'var(--obc-ok)' } }, state === 'busy' ? __('Opslaan…', 'online-basketball-coach') : state === 'ok' ? __('Opgeslagen', 'online-basketball-coach') : __('Niet opgeslagen. Probeer het opnieuw.', 'online-basketball-coach')));
	}

	function SeasonPlanTeam({ ctx }) {
		const [team, setTeam] = useBackState('SeasonPlanTeam.team', null);
		const [s, , setS] = useLoad(() => api(ctx.base + '/season-plan/team' + qs({ season_id: ctx.seasonId || '', team_id: team || '' })), [ctx.clubId, ctx.seasonId, team]);
		const [last, setLast] = useState(null);
		const [week, setWeek] = useBackState('SeasonPlanTeam.week', null);
		const [err, setErr] = useState(null);
		const [busy, setBusy] = useState(false);
		const [open, setOpen] = useState(null);
		const [card, setCard] = useState(false);
		const [ho, setHo] = useState(false);
		useEffect(() => { if (s.data) setLast(s.data); }, [s.data]);
		const d = s.data || last;
		if (s.error && !d) return h(ErrorNote, { error: s.error });
		if (!d) return h(Loading);
		if (!d.teams.length || !d.team) return h(Empty, null, __('Je bent in dit seizoen nog niet als trainer aan een team gekoppeld.', 'online-basketball-coach'));
		const call = (path, method, data) => { setBusy(true); return api(ctx.base + '/season-plan/team/' + d.team.id + path, { method, data }).then((r) => { setBusy(false); setErr(null); setS(r); setLast(r); return r; }, (e) => { setBusy(false); setErr(e); throw e; }); };
		const weeks = d.weeks;
		const first = weeks[0], lastW = weeks[weeks.length - 1];
		const cur = week || (weeks.some((w) => w.monday === d.today) ? d.today : first && d.today < first.monday ? first.monday : lastW ? lastW.monday : null);
		const idx = weeks.findIndex((w) => w.monday === cur);
		const w = weeks[idx] || null;
		const bNo = w ? w.block || (weeks.slice(idx).find((x) => x.block) || weeks.slice(0, idx).reverse().find((x) => x.block) || {}).block : null;
		const b = d.blocks.find((x) => x.no === bNo);
		const list = d.items.filter((i) => i.block === bNo);
		const notes = {}; d.notes.forEach((n) => { notes[n.week] = n; });
		const ended = d.blocks.filter((x) => x.to && x.to < d.today && x.to >= spAdd(d.today, -21)).pop();
		const t = b ? spTone(b.no) : null;
		const nav = (n) => { const x = weeks[idx + n]; if (x) setWeek(x.monday); };
		const navBtn = (n, label) => h('button', { type: 'button', className: 'obc-btn obc-btn--secondary obc-btn--sm', disabled: !weeks[idx + n], onClick: () => nav(n), 'aria-label': n < 0 ? __('Vorige week', 'online-basketball-coach') : __('Volgende week', 'online-basketball-coach') }, label);
		const teamPick = d.teams.length > 1 && (d.teams.length <= 4
			? h('div', { className: 'obc-seg', role: 'radiogroup', 'aria-label': __('Team', 'online-basketball-coach') }, d.teams.map((x) => h('button', { key: x.id, type: 'button', role: 'radio', 'aria-checked': x.id === d.team.id, className: cx('obc-seg__btn', x.id === d.team.id && 'is-active'), onClick: () => setTeam(x.id) }, x.name)))
			: h('select', { className: 'obc-input', value: d.team.id, onChange: (e) => setTeam(+e.target.value), 'aria-label': __('Team', 'online-basketball-coach') }, d.teams.map((x) => h('option', { key: x.id, value: x.id }, x.name + (x.mine ? ' · ' + __('mijn team', 'online-basketball-coach') : '')))));
		const row = (it) => h('li', { key: it.id, style: { display: 'flex', alignItems: 'center', gap: '12px', padding: '6px 14px', minHeight: '52px', borderBottom: '1px solid var(--obc-tint)' } },
			h('input', { type: 'checkbox', checked: !!it.done, disabled: !d.can_mark || busy, onChange: (e) => call('/marks', 'POST', { item_id: it.id, done: e.target.checked }).catch(() => {}), 'aria-label': sprintf(__('%s behandeld', 'online-basketball-coach'), it.title), style: { width: '22px', height: '22px', flexShrink: 0, accentColor: 'var(--obc-ok)' } }),
			spDot(it.type),
			h('button', { type: 'button', className: 'obc-linkbtn', onClick: () => setOpen(it.skill_id), style: { flex: 1, minWidth: 0, textAlign: 'left', display: 'flex', flexDirection: 'column', color: 'var(--obc-ink)', textDecoration: 'none', minHeight: '44px', justifyContent: 'center' } },
				h('span', { style: { fontSize: '15px', fontWeight: 600 } }, it.title, it.optional && ' ', it.optional && h(SpChoice, { on: true })),
				h('span', { className: 'obc-muted', style: { fontSize: '12px' } }, [it.type && it.type.name, it.done && sprintf(__('behandeld %s', 'online-basketball-coach'), spDate(it.done.at.slice(0, 10))) + (it.done.by ? ' · ' + it.done.by : '')].filter(Boolean).join(' · '))),
			h('span', { 'aria-hidden': true, style: { color: 'var(--obc-line-2)', fontSize: '18px' } }, '›'));
		const main = h('div', { style: { flex: '2 1 460px', minWidth: 0 } },
			h(Card, { title: __('Deze week', 'online-basketball-coach'), aside: w && h('span', { className: 'obc-inline' }, navBtn(-1, '‹'), h('span', { className: 'obc-mono obc-small', style: { whiteSpace: 'nowrap' } }, spWeekLabel(w)), navBtn(1, '›'), cur !== d.today && weeks.some((x) => x.monday === d.today) && h(Btn, { size: 'sm', kind: 'ghost', onClick: () => setWeek(null) }, __('Vandaag', 'online-basketball-coach'))) },
				!w ? h(Empty, null, __('Dit seizoen heeft nog geen trainingsweken.', 'online-basketball-coach')) : h(Fragment, null,
					w.skip && h(Alert, { tone: 'info' }, b ? sprintf(__('Vakantieweek. Hieronder staat blok %d.', 'online-basketball-coach'), b.no) : __('Vakantieweek.', 'online-basketball-coach')),
					!w.skip && !w.block && h(Alert, { tone: 'info' }, __('Na het laatste blok van het seizoen.', 'online-basketball-coach')),
					b && h('div', { className: 'obc-blockhead' },
						h(BlockCourt),
						h('div', { className: 'obc-blockhead__top' },
							h('span', { className: 'obc-blockhead__no' }, w.block ? sprintf(__('Blok %1$d · week %2$d van %3$d', 'online-basketball-coach'), b.no, w.n, b.weeks) : sprintf(__('Blok %d', 'online-basketball-coach'), b.no)),
							h('span', { className: 'obc-blockhead__date' }, h('svg', { viewBox: '0 0 16 16', width: 16, height: 16, 'aria-hidden': true }, h('rect', { x: 2, y: 3, width: 12, height: 11, rx: 2, fill: 'none', stroke: 'currentColor', strokeWidth: 1.5 }), h('path', { d: 'M2 6.5h12M5.5 1.5v3M10.5 1.5v3', stroke: 'currentColor', strokeWidth: 1.5, strokeLinecap: 'round' })), spRange(b))),
						b.theme && h('h2', { className: 'obc-blockhead__title' }, b.theme),
						b.focus && spFocus(b.focus, 'obc-blockhead__focus')),
					b && b.note && h(SpTip, { value: b.note }),
					b && d.moments && d.moments[bNo] && h(SpMoments, { m: d.moments[bNo] }),
					b && (d.goals || []).some((g) => g.block === bNo) && h('div', { className: 'obc-mc__open' },
						h(Btn, { onClick: () => setCard(true) }, __('Wedstrijdkaart afdrukken', 'online-basketball-coach')),
						d.coach && h(Btn, { onClick: () => setCard('coach') }, __('Coachkaart afdrukken', 'online-basketball-coach')),
						h('span', { className: 'obc-muted obc-small' }, d.coach ? __('Eén A4 voor de wedstrijd, en één A4 met wat je als coach doet in iedere training van dit blok.', 'online-basketball-coach') : __('Eén A4 voor de wedstrijd: aandachtspunten van dit blok, wat je doet in de time-out en na afloop.', 'online-basketball-coach'))),
					card === true && b && h(MatchCardPrint, { club: ctx.club, who: d.team.name, season: d.season && d.season.name, block: b, goals: d.goals.filter((g) => g.block === bNo), moments: (d.moments || {})[bNo], onClose: () => setCard(false) }),
					card === 'coach' && b && h(CoachCardPrint, { club: ctx.club, who: d.team.name, season: d.season && d.season.name, age: d.age, block: b, goals: d.goals.filter((g) => g.block === bNo), moments: (d.moments || {})[bNo], texts: d.coach, onClose: () => setCard(false) }),
					b && (d.goals || []).some((g) => g.block === bNo) && h(LrnGoalLinks, { goals: d.goals.filter((g) => g.block === bNo), age: d.age, block: bNo }),
					b && CFG.leerlijn && d.age && (d.goals || []).some((g) => g.block === bNo && !g.from) && h(SpExample, { key: d.team.id + '-' + bNo, ctx, team: d.team.id, block: bNo, mine: !!(d.teams.find((x) => x.id === d.team.id) || {}).mine }),
					b && CFG.leerlijn && d.evals && h(SpEval, { goals: d.goals || [], block: bNo, evals: d.evals, treated: d.treated, can: d.can_mark && !busy, onSet: (data) => call('/evaluation', 'PUT', data).catch(() => {}), onRepeat: d.can_plan && d.blocks.some((x) => x.no === bNo + 1) ? (goal) => call('/herhaling', 'POST', { block: bNo, goal }).catch(() => {}) : null }),
					list.length
						? h('ul', { className: 'obc-list', style: { border: '1px solid var(--obc-line)', borderRadius: 'var(--obc-radius)', overflow: 'hidden', margin: 0, padding: 0 } }, list.map(row))
						: b && !(d.goals || []).some((g) => g.block === bNo) && h(Empty, null, __('Voor dit blok staan nog geen leerdoelen gepland. Kies ze bij Planning per leeftijd.', 'online-basketball-coach')),
					(d.teams.find((x) => x.id === d.team.id) || {}).mine && h('div', null, h(Btn, { onClick: () => { try { window.sessionStorage.setItem(TR_NEW, JSON.stringify({ team: d.team.id, week: w.monday })); } catch (e) { /* private mode */ } go('trainingen'); } }, __('Training maken voor deze week', 'online-basketball-coach'))),
					h(SpNote, { key: d.team.id + '-' + w.monday, week: w, value: (notes[w.monday] || {}).note, can: d.can_mark, onSave: (text) => call('/notes', 'PUT', { week: w.monday, note: text }) }))));
		const side = h('div', { style: { flex: '1 1 300px', minWidth: 0, display: 'flex', flexDirection: 'column', gap: '16px' } },
			// Progress counts the ticked skills of the library; planning with the leerlijn only has none (see Wat is getraind).
			d.mode !== 'goals' && h(Card, { title: sprintf(__('Voortgang %s', 'online-basketball-coach'), d.team.name) }, d.blocks.map((x) => {
				const its = d.items.filter((i) => i.block === x.no); const done = its.filter((i) => i.done).length; const pct = its.length ? Math.round(done / its.length * 100) : 0;
				const missed = x.to && x.to < d.today ? its.filter((i) => !i.done) : [];
				return h('div', { key: x.no, style: { display: 'flex', flexDirection: 'column', gap: '5px' } },
					h('div', { style: { display: 'flex', justifyContent: 'space-between', gap: '8px', fontSize: '13px' } }, h('span', null, h('strong', null, sprintf(__('Blok %d', 'online-basketball-coach'), x.no)), x.theme && h('span', { className: 'obc-muted' }, ' · ' + x.theme)), h('span', { className: 'obc-mono obc-small' }, done + '/' + its.length)),
					h('div', { style: { height: '7px', borderRadius: '99px', background: 'var(--obc-tint)', overflow: 'hidden' } }, h('div', { style: { height: '100%', width: pct + '%', background: spTone(x.no)[1], borderRadius: '99px' } })),
					missed.length > 0 && h('span', { className: 'obc-small', style: { color: 'var(--obc-warn)' } }, sprintf(__('Niet behandeld: %s', 'online-basketball-coach'), missed.map((i) => i.title).join(', '))));
			})),
			CFG.leerlijn && d.age && (d.goals || []).length > 0 && h(Card, { title: __('Overdracht', 'online-basketball-coach') },
				h('p', { className: 'obc-small', style: { margin: '0 0 10px' } }, __('Aan het eind van het seizoen: per pijler hoever het team kwam, wat nog open staat en jouw aandachtspunten voor de volgende trainer.', 'online-basketball-coach')),
				h(Btn, { onClick: () => setHo(true) }, __('Overdracht invullen en afdrukken', 'online-basketball-coach'))),
			ho && h(HandoverPrint, { ctx, teamId: d.team.id, onClose: () => setHo(false) }),
			d.notes.length > 0 && h(Card, { title: __('Notities', 'online-basketball-coach'), pad: false },
				h('ul', { className: 'obc-list', style: { margin: 0, padding: '4px 16px 10px' } }, d.notes.slice(0, 12).map((n) => { const nw = weeks.find((x) => x.monday === n.week); return h('li', { key: n.week, style: { display: 'flex', flexDirection: 'column', gap: '2px' } },
					h('button', { type: 'button', className: 'obc-linkbtn obc-mono obc-small', onClick: () => setWeek(n.week), style: { textAlign: 'left' } }, nw ? spWeekLabel(nw) + (nw.block ? ' · ' + sprintf(__('blok %d', 'online-basketball-coach'), nw.block) : '') : spDate(n.week)),
					h('span', { style: { fontSize: '13.5px', whiteSpace: 'pre-wrap' } }, n.note)); }))));
		return h(Fragment, null,
			h('div', { className: 'obc-toolbar' }, h('div', { className: 'obc-filters' }, teamPick || h('strong', null, d.team.name), d.team.category && h('span', { className: 'obc-muted obc-small' }, d.team.category)), d.pdf_url ? h('a', { className: 'obc-btn obc-btn--secondary', href: d.pdf_url, target: '_blank', rel: 'noopener' }, __('Pdf', 'online-basketball-coach')) : CFG.demo && demoPdf(__('Pdf', 'online-basketball-coach'))),
			h(ErrorNote, { error: err, onClose: () => setErr(null) }),
			ended && d.can_mark && (d.goals || []).some((g) => g.block === ended.no) && h(Alert, { tone: 'warn' }, h('strong', null, sprintf(__('Blok %d is afgelopen.', 'online-basketball-coach'), ended.no)), ' ', 
				(d.goals || []).some((g) => g.block === ended.no) && h(Fragment, null, __('Vul de blokevaluatie van de leerdoelen in.', 'online-basketball-coach'), ' ', h('button', { type: 'button', className: 'obc-linkbtn', onClick: () => { const lw = weeks.filter((x) => x.block === ended.no).pop(); if (lw) setWeek(lw.monday); } }, sprintf(__('Naar blok %d', 'online-basketball-coach'), ended.no)))),
			h('div', { style: { display: 'flex', gap: '16px', alignItems: 'flex-start', flexWrap: 'wrap' } }, main, side),
			open && h(SpSkill, { key: open, ctx, id: open, onClose: () => setOpen(null), onOpen: setOpen }));
	}

	/* ---------------- diagrams: drawing a basketball court (exercises and skills) ---------------- */

	const DG = { W: 150, H: 280, HALF: 140, INK: '#12293b', ACC: '#fc6719', DEF: '#015c8c' };
	/** Colours for players, lines, text and the other objects. '' is the default look; 'orange' is also what older diagrams use. */
	const DG_COLORS = [['', __('Standaard', 'online-basketball-coach'), null], ['blue', __('Blauw', 'online-basketball-coach'), '#1d4ed8'], ['red', __('Rood', 'online-basketball-coach'), '#b91c1c'], ['orange', __('Oranje', 'online-basketball-coach'), DG.ACC], ['green', __('Groen', 'online-basketball-coach'), '#15803d'], ['purple', __('Paars', 'online-basketball-coach'), '#7c3aed'], ['grey', __('Grijs', 'online-basketball-coach'), '#5b6b78']];
	const dgHex = (c) => { const x = c ? DG_COLORS.find((k) => k[0] === c) : null; return x ? x[2] : null; };
	/** Kleuren per soort: one colour per kind of player and line, so a diagram reads at a glance. */
	const DG_AUTO = { player: { attack: 'blue', ball: 'orange', alt: 'green', defense: 'red' }, line: { move: '', pass: 'grey', dribble: 'orange', screen: 'green' }, misc: { text: 'purple' } };
	const dgAuto = (o) => (o.kind === 'player' ? DG_AUTO.player[o.style] : o.kind === 'line' ? DG_AUTO.line[o.type] : DG_AUTO.misc[o.what]) || '';
	const DG_RAW = {
		straight: [['M', 0, 0], ['L', 150, 150]],
		curve: [['M', 0, 0], ['Q', 150, 0, 150, 150]],
		corner: [['M', 0, 0], ['L', 150, 0], ['L', 150, 150]],
		cornerCurve: [['M', 0, 0], ['L', 150, 0], ['Q', 200, 75, 150, 150]],
		curveCorner: [['M', 0, 0], ['Q', -50, 75, 0, 150], ['L', 150, 150]],
		sCurve: [['M', 0, 0], ['Q', 75, 0, 75, 75], ['Q', 75, 150, 150, 150]],
		cornerSCurve: [['M', 0, 75], ['L', 0, 0], ['Q', 75, 0, 75, 75], ['Q', 75, 150, 150, 150]],
	};
	const DG_SHAPES = [['straight', __('Recht', 'online-basketball-coach')], ['curve', __('Bocht', 'online-basketball-coach')], ['corner', __('Hoek', 'online-basketball-coach')], ['cornerCurve', __('Hoek met bocht', 'online-basketball-coach')], ['curveCorner', __('Bocht met hoek', 'online-basketball-coach')], ['sCurve', __('S-bocht', 'online-basketball-coach')], ['cornerSCurve', __('Hoek met S-bocht', 'online-basketball-coach')]];
	const DG_LINES = [['move', __('Loopactie', 'online-basketball-coach')], ['pass', __('Pass', 'online-basketball-coach')], ['dribble', __('Dribbel', 'online-basketball-coach')], ['screen', __('Screen', 'online-basketball-coach')]];
	const DG_PSTYLES = [['attack', __('Aanvaller', 'online-basketball-coach')], ['ball', __('Met bal', 'online-basketball-coach')], ['alt', __('Gevuld', 'online-basketball-coach')], ['defense', __('Verdediger', 'online-basketball-coach')]];
	const DG_MISC = [
		['basket', __('Basket', 'online-basketball-coach'), 'M-4.5 -3 L4.5 -3 M0 -3 L0 -2 M1.6 0 A1.6 1.6 0 1 1 -1.6 0 A1.6 1.6 0 1 1 1.6 0', 'none'],
		['ball', __('Bal', 'online-basketball-coach'), 'M2.5 0 A2.5 2.5 0 1 1 -2.5 0 A2.5 2.5 0 1 1 2.5 0', DG.ACC],
		['pole', __('Paal', 'online-basketball-coach'), 'M-1.5 -5 L3.5 -3.3 L-1.5 -3.3 L-1.5 5 Z', DG.INK],
		['pylon', __('Pion', 'online-basketball-coach'), 'M-1.2 -4 L-3.5 3.5 Q0 4.8 3.5 3.5 L1.2 -4 Q0 -4.7 -1.2 -4 Z', DG.ACC],
		['text', __('Tekst', 'online-basketball-coach'), 'M-4 -4 L4 -4 M0 -4 L0 4.5', 'none'],
	];
	const DG_LAYERS = [['bucket', __('Bucket', 'online-basketball-coach')], ['lane', __('Vakmarkeringen', 'online-basketball-coach')], ['three', __('Driepuntslijn', 'online-basketball-coach')], ['center', __('Middencirkel', 'online-basketball-coach')], ['nocharge', __('No charge zone', 'online-basketball-coach')]];
	const dgField = (f) => Object.assign({ size: 'full', margin: true }, f || {}, { layers: Object.assign({ bucket: true, lane: true, three: true, center: true, nocharge: true }, (f && f.layers) || {}) });
	const dgR = (v) => Math.round(v * 10) / 10;
	let dgSeq = 1;
	const dgId = () => 'd' + Date.now().toString(36) + (dgSeq++);
	const dgNodes = (raw, s, ox, oy) => raw.map((r) => (r[0] === 'Q' ? { t: 'Q', cx: dgR(r[1] * s + ox), cy: dgR(r[2] * s + oy), x: dgR(r[3] * s + ox), y: dgR(r[4] * s + oy) } : { t: r[0], x: dgR(r[1] * s + ox), y: dgR(r[2] * s + oy) }));
	const dgPath = (nodes) => nodes.map((n) => (n.t === 'Q' ? 'Q ' + dgR(n.cx) + ' ' + dgR(n.cy) + ' ' + dgR(n.x) + ' ' + dgR(n.y) : n.t + ' ' + dgR(n.x) + ' ' + dgR(n.y))).join(' ');
	function dgSample(nodes) {
		const pts = []; let p = null;
		nodes.forEach((n) => {
			if (n.t === 'Q' && p) { for (let i = 1; i <= 20; i++) { const t = i / 20, u = 1 - t; pts.push({ x: u * u * p.x + 2 * u * t * n.cx + t * t * n.x, y: u * u * p.y + 2 * u * t * n.cy + t * t * n.y }); } } else pts.push({ x: n.x, y: n.y });
			p = { x: n.x, y: n.y };
		});
		return pts;
	}
	function dgEndDir(nodes) {
		const n = nodes[nodes.length - 1], p = nodes[nodes.length - 2];
		const dx = n.t === 'Q' ? n.x - n.cx : n.x - p.x, dy = n.t === 'Q' ? n.y - n.cy : n.y - p.y;
		const l = Math.hypot(dx, dy) || 1; return { x: dx / l, y: dy / l };
	}
	function dgWave(pts) {
		const segs = []; let L = 0;
		for (let i = 1; i < pts.length; i++) { const a = pts[i - 1], b = pts[i], len = Math.hypot(b.x - a.x, b.y - a.y); if (len < 1e-6) continue; segs.push({ a, b, len, s0: L }); L += len; }
		if (!segs.length) return '';
		const stop = Math.max(0, L - 3.5); let out = 'M ' + dgR(pts[0].x) + ' ' + dgR(pts[0].y); let k = 0;
		for (let s = 0.35; s < stop; s += 0.35) {
			while (k < segs.length - 1 && segs[k].s0 + segs[k].len < s) k++;
			const g = segs[k], t = (s - g.s0) / g.len, dx = (g.b.x - g.a.x) / g.len, dy = (g.b.y - g.a.y) / g.len, amp = 1.4 * Math.sin(2 * Math.PI * s / 4);
			out += ' L ' + dgR(g.a.x + (g.b.x - g.a.x) * t - dy * amp) + ' ' + dgR(g.a.y + (g.b.y - g.a.y) * t + dx * amp);
		}
		const e = pts[pts.length - 1]; return out + ' L ' + dgR(e.x) + ' ' + dgR(e.y);
	}
	/** Court lines in units of 10 cm (FIBA: 15 × 28 m); the attacked basket is at the top. */
	function dgCourt(f) {
		const L = f.layers, full = f.size === 'full', st = { fill: 'none', stroke: DG.INK, strokeWidth: 0.45 }, els = [];
		const P = (key, d, extra) => els.push(h('path', Object.assign({ key, d }, st, extra || {})));
		P('out', 'M0 0 H150 V' + (full ? DG.H : DG.HALF) + ' H0 Z');
		if (full) { P('mid', 'M0 140 H150'); if (L.center) P('cc', 'M57 140 A18 18 0 1 1 93 140 A18 18 0 1 1 57 140'); } else if (L.center) P('cc', 'M57 140 A18 18 0 0 1 93 140');
		(full ? [true, false] : [true]).forEach((top) => {
			const y = (v) => (top ? v : DG.H - v), sw = (v) => (top ? v : 1 - v), k = top ? 't' : 'b';
			P(k + 'bb', 'M66 ' + y(12) + ' H84 M75 ' + y(12) + ' V' + y(13.5), { strokeWidth: 0.7 });
			P(k + 'ring', 'M77.25 ' + y(15.75) + ' A2.25 2.25 0 1 1 72.75 ' + y(15.75) + ' A2.25 2.25 0 1 1 77.25 ' + y(15.75));
			if (L.bucket) {
				P(k + 'key', 'M50.5 ' + y(0) + ' V' + y(58) + ' H99.5 V' + y(0));
				P(k + 'ft', 'M57 ' + y(58) + ' A18 18 0 0 ' + sw(0) + ' 93 ' + y(58));
				P(k + 'ftd', 'M57 ' + y(58) + ' A18 18 0 0 ' + sw(1) + ' 93 ' + y(58), { strokeDasharray: '1.6 1.6' });
				if (L.lane) P(k + 'lane', [17.5, 26, 34.5, 43].map((v) => 'M50.5 ' + y(v) + ' H48.5 M99.5 ' + y(v) + ' H101.5').join(' '));
			}
			if (L.three) P(k + '3', 'M9 ' + y(0) + ' V' + y(29.9) + ' A67.5 67.5 0 0 ' + sw(0) + ' 141 ' + y(29.9) + ' V' + y(0));
			if (L.nocharge) P(k + 'nc', 'M62.5 ' + y(12) + ' V' + y(15.75) + ' A12.5 12.5 0 0 ' + sw(0) + ' 87.5 ' + y(15.75) + ' V' + y(12));
		});
		return els;
	}
	const dgBox = (f) => { const m = f.margin ? 12 : 3; return [-m, -m, DG.W + 2 * m, (f.size === 'full' ? DG.H : DG.HALF) + 2 * m]; };
	const DG_FONT = "'Instrument Sans', Arial, sans-serif";
	/** Size of a text in a diagram (field units): readable on a phone and in print. */
	const DG_TEXT = 6.5;
	function dgLine(o, ev, sel) {
		if (!o.nodes || o.nodes.length < 2) return null;
		const pts = dgSample(o.nodes), d = dgPath(o.nodes), end = pts[pts.length - 1], dir = dgEndDir(o.nodes), nx = -dir.y, ny = dir.x, col = dgHex(o.color) || DG.INK, k = [];
		// Selected: a soft halo under the line, so its own colour stays visible.
		if (sel) k.push(h('path', { key: 'hl', d, fill: 'none', stroke: DG.ACC, strokeOpacity: 0.35, strokeWidth: 2.6, strokeLinecap: 'round', strokeLinejoin: 'round', 'data-ui': '1' }));
		if (o.type === 'dribble') k.push(h('path', { key: 'w', d: dgWave(pts), fill: 'none', stroke: col, strokeWidth: 0.45, strokeLinejoin: 'round' }));
		else k.push(h('path', { key: 'p', d, fill: 'none', stroke: col, strokeWidth: 0.6, strokeDasharray: o.type === 'pass' ? '2 1.6' : undefined }));
		if (o.type === 'screen') k.push(h('line', { key: 's', x1: dgR(end.x + nx * 3.2), y1: dgR(end.y + ny * 3.2), x2: dgR(end.x - nx * 3.2), y2: dgR(end.y - ny * 3.2), stroke: col, strokeWidth: 0.7 }));
		else { const tx = end.x + dir.x * 0.6, ty = end.y + dir.y * 0.6, bx = tx - dir.x * 4.4, by = ty - dir.y * 4.4; k.push(h('polygon', { key: 'a', points: dgR(tx) + ',' + dgR(ty) + ' ' + dgR(bx + nx * 2) + ',' + dgR(by + ny * 2) + ' ' + dgR(bx - nx * 2) + ',' + dgR(by - ny * 2), fill: col, stroke: col, strokeWidth: 0.3, strokeLinejoin: 'round' })); }
		if (ev.onPointerDown) k.push(h('path', { key: 'hit', d, fill: 'none', stroke: 'transparent', strokeWidth: 4, pointerEvents: 'stroke', 'data-ui': '1' }));
		return h('g', Object.assign({ key: o.id }, ev), k);
	}
	function dgPlayer(o, ev, sel) {
		const k = [], c = dgHex(o.color) || (o.style === 'defense' ? DG.DEF : DG.INK);
		if (o.style === 'ball') k.push(h('circle', { key: 'c', r: 4.3, fill: '#fff', stroke: c, strokeWidth: 0.55 }));
		else if (o.style === 'alt') k.push(h('circle', { key: 'c', r: 4.3, fill: c }));
		else k.push(h('circle', { key: 'c', r: 4.3, fill: 'transparent', 'data-ui': '1' }));
		// Larger, with a white edge, so numbers stay readable on lines and in print; inside a circle it has to fit.
		const ring = o.style === 'ball' || o.style === 'alt';
		k.push(h('text', { key: 't', textAnchor: 'middle', dominantBaseline: 'central', y: 0.2, fontSize: ring ? 6.2 : o.style === 'defense' ? 6.5 : 7.5, fontWeight: 700, fontFamily: DG_FONT, fill: o.style === 'alt' ? '#fff' : c, stroke: o.style === 'alt' ? undefined : '#fff', strokeWidth: o.style === 'alt' ? undefined : 1.3, paintOrder: 'stroke', style: { userSelect: 'none' } }, o.label));
		if (sel) k.push(h('circle', { key: 's', r: 6.2, fill: 'none', stroke: c === DG.ACC ? DG.INK : DG.ACC, strokeWidth: 0.45, strokeDasharray: '1.4 1', 'data-ui': '1' }));
		return h('g', Object.assign({ key: o.id, transform: 'translate(' + dgR(o.x) + ' ' + dgR(o.y) + ')' }, ev), k);
	}
	function dgMisc(o, ev, sel, onRot) {
		const k = [], st = { stroke: DG.INK, strokeWidth: 0.4 }, col = dgHex(o.color);
		if (o.what === 'basket') k.push(h('path', { key: 'b', d: 'M-9 0 H9 M0 0 V1.5 M2.25 3.75 A2.25 2.25 0 1 1 -2.25 3.75 A2.25 2.25 0 1 1 2.25 3.75', fill: 'none', stroke: col || DG.INK, strokeWidth: 0.6 }));
		if (o.what === 'ball') k.push(h('circle', Object.assign({ key: 'b', r: 1.9, fill: col || DG.ACC }, st)));
		if (o.what === 'pole') k.push(h('path', Object.assign({ key: 'b', d: 'M0 -5 L3.75 -3.75 L0 -3.75 L0 5 Z', fill: col || DG.INK }, st)));
		if (o.what === 'pylon') k.push(h('path', Object.assign({ key: 'b', d: 'M-1.1 -3 L-3.2 3 Q0 4.2 3.2 3 L1.1 -3 Q0 -3.6 -1.1 -3 Z', fill: col || DG.ACC }, st)));
		if (o.what === 'text') k.push(h('text', { key: 'b', textAnchor: 'middle', dominantBaseline: 'central', fontSize: DG_TEXT, fontWeight: 600, fontFamily: DG_FONT, fill: col || DG.INK, stroke: '#fff', strokeWidth: 1.8, paintOrder: 'stroke', style: { userSelect: 'none' } }, o.label));
		if (ev.onPointerDown) k.push(h('circle', { key: 'hit', r: 5, fill: 'transparent', 'data-ui': '1' }));
		if (sel) {
			const w = o.what === 'text' ? Math.max(12, (o.label || '').length * DG_TEXT * 0.56 + 4) : o.what === 'basket' ? 21 : 12;
			k.push(h('rect', { key: 's', x: -w / 2, y: -6, width: w, height: 12, rx: 1.5, fill: 'none', stroke: DG.ACC, strokeWidth: 0.45, strokeDasharray: '1.4 1', 'data-ui': '1' }));
			if (o.what !== 'ball' && onRot) {
				k.push(h('line', { key: 'rl', x1: 0, y1: -6, x2: 0, y2: -10, stroke: DG.ACC, strokeWidth: 0.4, 'data-ui': '1' }));
				k.push(h('circle', { key: 'rh', cx: 0, cy: -11.5, r: 1.9, fill: '#fff', stroke: DG.ACC, strokeWidth: 0.5, style: { cursor: 'grab' }, 'data-ui': '1', onPointerDown: onRot }));
			}
		}
		return h('g', Object.assign({ key: o.id, transform: 'translate(' + dgR(o.x) + ' ' + dgR(o.y) + ') rotate(' + (o.rot || 0) + ')' }, ev), k);
	}
	/** Shapes of a diagram: lines under objects under players. */
	function dgShapes(objects, ev, isSel, onRot) {
		const out = [];
		objects.filter((o) => o.kind === 'line').forEach((o) => out.push(dgLine(o, ev(o), isSel(o.id))));
		objects.filter((o) => o.kind === 'misc').forEach((o) => out.push(dgMisc(o, ev(o), isSel(o.id), onRot && onRot(o))));
		objects.filter((o) => o.kind === 'player').forEach((o) => out.push(dgPlayer(o, ev(o), isSel(o.id))));
		return out.filter(Boolean);
	}

	/** Underlay (an image to trace, e.g. from a pdf): placed in the field box, then scaled and shifted. */
	const dgUnder = (u, vb) => { const sc = u.scale || 1, w = vb[2] * sc, hh = vb[3] * sc; return { x: dgR(vb[0] + (vb[2] - w) / 2 + (u.dx || 0)), y: dgR(vb[1] + (vb[3] - hh) / 2 + (u.dy || 0)), width: dgR(w), height: dgR(hh) }; };
	/** An image file as a jpeg data url of at most 1200 px, for the underlay. */
	function dgImageUrl(src) {
		return new Promise((resolve, reject) => {
			const img = new Image();
			img.onload = () => {
				const k = Math.min(1, 1200 / Math.max(img.width, img.height)), cv = document.createElement('canvas');
				cv.width = Math.max(1, Math.round(img.width * k)); cv.height = Math.max(1, Math.round(img.height * k));
				const x = cv.getContext('2d'); x.fillStyle = '#fff'; x.fillRect(0, 0, cv.width, cv.height); x.drawImage(img, 0, 0, cv.width, cv.height);
				let q = 0.85, url = cv.toDataURL('image/jpeg', q);
				while (url.length > 480000 && q > 0.4) { q -= 0.15; url = cv.toDataURL('image/jpeg', q); }
				resolve(url);
			};
			img.onerror = () => reject(new Error(__('Deze afbeelding kon niet worden gelezen.', 'online-basketball-coach')));
			img.src = src;
		});
	}

	/** Claude turns the picture into players and lines (server: DiagramVision); the picture stays as underlay to check. */
	const dgRecognize = (ctx, src) => api(ctx.base + '/exercises/recognize', { method: 'POST', data: { image: src } }).then((r) => r.diagram);

	/** A new diagram continues from the previous one: same field, players and lines; no caption or underlay. */
	const dgFollow = (prev) => (prev && (prev.objects || []).length ? { caption: '', field: prev.field, objects: prev.objects } : null);

	/** A diagram for reading (exercise, skill, print). Not yet traced: the underlay image itself. */
	function DiagramSvg({ value, maxHeight }) {
		if (value && value.underlay && value.underlay.src && !(value.objects || []).length) {
			return h('div', { style: { position: 'relative', background: '#fff' } },
				h('img', { src: value.underlay.src, alt: value.caption || __('Diagram', 'online-basketball-coach'), style: { width: '100%', height: 'auto', maxHeight: maxHeight || 360, objectFit: 'contain', display: 'block' } }));
		}
		const f = dgField(value && value.field);
		const vb = dgBox(f);
		const objs = ((value && value.objects) || []).map((o, i) => Object.assign({ id: 'r' + i }, o));
		return h('svg', { viewBox: vb.join(' '), xmlns: 'http://www.w3.org/2000/svg', role: 'img', 'aria-label': (value && value.caption) || __('Diagram', 'online-basketball-coach'), style: { width: '100%', height: 'auto', maxHeight: maxHeight || 360, display: 'block' } },
			h('rect', { x: vb[0], y: vb[1], width: vb[2], height: vb[3], fill: '#fff' }),
			h('g', null, dgCourt(f)),
			dgShapes(objs, () => ({}), () => false, null));
	}

	/**
	 * Playing a diagram: the lines are acted out one by one in the order they were drawn. A movement, dribble or
	 * screen line moves the player at its start (or the player who did the previous line, when it continues from it);
	 * a pass sends the ball to the player nearest its end. The ball starts with the player drawn "with ball", or with
	 * whoever passes or dribbles first. Lines appear while they are played. Times in seconds.
	 */
	function dgAnimPlan(objects) {
		const objs = (objects || []).map((o, i) => Object.assign({ id: 'r' + i }, o));
		const pos = {};
		objs.forEach((o) => { if (o.kind === 'player') pos[o.id] = { x: o.x, y: o.y }; });
		// Nearest player; one who already moved counts as a bit further, so a line from a drawn player stays his.
		const moved = {};
		const near = (p, max, fresh) => { let best = null, bd = max; Object.keys(pos).forEach((id) => { const d = Math.hypot(pos[id].x - p.x, pos[id].y - p.y) + (fresh && moved[id] ? 4 : 0); if (d < bd) { bd = d; best = id; } }); return best; };
		let holder = (objs.find((o) => o.kind === 'player' && o.style === 'ball') || {}).id || null;
		const mball = objs.find((o) => o.kind === 'misc' && o.what === 'ball');
		if (!holder && mball) holder = near(mball, 12);
		const steps = []; let t = 0.6, hasBall = !!holder;
		objs.forEach((o) => {
			if (o.kind !== 'line' || !o.nodes || o.nodes.length < 2) return;
			const pts = dgSample(o.nodes), cum = [0];
			for (let i = 1; i < pts.length; i++) cum.push(cum[i - 1] + Math.hypot(pts[i].x - pts[i - 1].x, pts[i].y - pts[i - 1].y));
			const L = cum[cum.length - 1] || 1, start = pts[0], end = pts[pts.length - 1];
			// The player at its start; else the one who ended an earlier line there (latest first); else a player a bit further off.
			let owner = near(start, 9, true);
			if (!owner) { const c = steps.slice().reverse().find((q) => Math.hypot(q.end.x - start.x, q.end.y - start.y) < 6 && (q.kind === 'pass' ? q.to : q.owner)); if (c) owner = c.kind === 'pass' ? c.to : c.owner; }
			if (!owner) owner = near(start, 13);
			const kind = o.type === 'pass' ? 'pass' : 'move';
			const dur = kind === 'pass' ? Math.min(1.2, Math.max(0.5, 0.35 + L / 90)) : Math.min(2.2, Math.max(0.8, 0.5 + L / 45));
			const s = { id: o.id, kind, type: o.type, owner, pts, cum, L, end, t0: t, t1: t + dur };
			if (kind === 'pass') {
				if (!holder && owner) holder = owner;
				s.from = owner || holder; s.to = near(end, 12); hasBall = true;
			} else {
				if (o.type === 'dribble' && owner && !holder) { holder = owner; hasBall = true; }
				if (owner) { pos[owner] = { x: end.x, y: end.y }; moved[owner] = true; }
			}
			steps.push(s); t = s.t1 + 0.25;
		});
		// A pass that ends at the basket is a shot; a last dribble that ends near the basket is a drive with a finish.
		const ballSteps = steps.filter((s) => s.kind === 'pass' || s.type === 'dribble');
		steps.forEach((s) => {
			if (s.kind === 'pass' && !s.to && Math.hypot(s.end.x - DG_BASKET.x, s.end.y - DG_BASKET.y) < 9) s.shot = true;
			if (s.type === 'dribble' && s === ballSteps[ballSteps.length - 1] && Math.hypot(s.end.x - DG_BASKET.x, s.end.y - DG_BASKET.y) < 16) { s.finish = true; t = Math.max(t, s.t1 + 0.7); }
		});
		// holder is only set before the first pass or dribble: it is who has the ball at the start.
		const plan = { steps, dur: t + 1.2, holder, ball: hasBall };
		plan.track = plan.ball ? dgDefense(objs, plan) : null;
		return plan;
	}

	/** The attacked basket (at the top of the drawing). */
	const DG_BASKET = { x: 75, y: 15.75 };
	const dgUnit = (a, b) => { const dx = b.x - a.x, dy = b.y - a.y, l = Math.hypot(dx, dy) || 1; return { x: dx / l, y: dy / l, l }; };
	const dgLerp = (a, b, f) => ({ x: a.x + (b.x - a.x) * f, y: a.y + (b.y - a.y) * f });

	/**
	 * What the attack does at time t: positions, the ball, lines drawn so far. flight: a pass on its way (to = the
	 * receiver, shot = a shot); shotAt: when the ball left for the basket (shot or finish).
	 */
	function dgAnimState(objs, plan, t) {
		const pos = {}, part = {};
		objs.forEach((o) => { if (o.kind === 'player') pos[o.id] = { x: o.x, y: o.y }; });
		let holder = plan.holder, ball = null, dribbling = null, flight = null, shotAt = null, shooter = null;
		const ease = (f) => (f < 0.5 ? 2 * f * f : 1 - Math.pow(-2 * f + 2, 2) / 2);
		plan.steps.forEach((s) => {
			if (t < s.t0) { part[s.id] = 0; return; }
			const raw = Math.min(1, (t - s.t0) / (s.t1 - s.t0)), f = ease(raw), p = dgAt(s, f);
			part[s.id] = raw >= 1 ? 1 : { f, p };
			if (s.kind === 'pass') {
				if (s.shot) { shotAt = s.t0; shooter = s.from; }
				if (raw < 1) { holder = null; ball = { x: p.x, y: p.y }; flight = { to: s.to, shot: !!s.shot, from: s.from }; } else { holder = s.to; ball = s.to ? null : { x: s.end.x, y: s.end.y }; flight = null; }
			} else if (s.owner) {
				// A loose ball (a pass that reached no one) goes with the player who starts next to it.
				if (!holder && ball && !shotAt && Math.hypot(ball.x - s.pts[0].x, ball.y - s.pts[0].y) < 8) { holder = s.owner; ball = null; }
				pos[s.owner] = { x: p.x, y: p.y };
				if (raw < 1 && s.type === 'dribble' && s.owner === holder) dribbling = t - s.t0;
				// The finish: after the drive the ball goes up to the basket.
				if (s.finish && raw >= 1 && s.owner === holder) {
					const g = Math.min(1, (t - s.t1) / 0.45), from = { x: pos[s.owner].x + 3.6, y: pos[s.owner].y - 3.6 };
					shotAt = s.t1; shooter = s.owner;
					if (g > 0) { holder = null; ball = { x: from.x + (DG_BASKET.x - from.x) * g, y: from.y + (DG_BASKET.y - from.y) * g - 6 * Math.sin(g * Math.PI) }; flight = g < 1 ? { shot: true, from: s.owner } : null; }
				}
			}
		});
		return { pos, part, holder, ball, dribbling, flight, shotAt, shooter };
	}

	/**
	 * The defenders without lines of their own play along, after the rules of the TC (situations 1–11): on the ball
	 * between ball and basket; one pass away in the gap; at the help side between ball, man and basket; a close-out
	 * when the pass to their man is on its way; back on the shortest line when beaten; the nearest helper steps into
	 * the line of a drive that beat its defender (his man is then free) and recovers when the ball is gone; around a
	 * screen on the ball side (over); the nearest defender contests a shot, the others box out and then go to the
	 * ball. A defender is matched to an attacker by number (X1 – 1), otherwise to the nearest one. Where the coach
	 * drew him (for instance in deny) stays his own place relative to that, until his task changes. They react a
	 * moment late, so a quick drive can beat them. A defender without a man (man-minder, 26 and 28) protects the
	 * basket on the line to the ball and steps up to stop the ball close to the basket. Returns positions per tick of
	 * 1/30 s, of these defenders and of the attackers who play along (see attack below).
	 */
	function dgDefense(objs, plan) {
		const owners = {};
		plan.steps.forEach((s) => { if (s.owner) owners[s.owner] = true; });
		const att = objs.filter((o) => o.kind === 'player' && (o.style === 'attack' || o.style === 'ball'));
		const defs = objs.filter((o) => o.kind === 'player' && o.style === 'defense' && !owners[o.id]);
		const allDefs = objs.filter((o) => o.kind === 'player' && o.style === 'defense');
		const shots = plan.steps.some((s) => s.shot || s.finish), drives = plan.steps.some((s) => s.type === 'dribble');
		if (!att.length || (!defs.length && !shots && !drives)) return null;
		// Matching: X1 guards 1; the rest to the nearest free attacker.
		const man = {}, taken = {};
		const num = (l) => { const m = String(l || '').match(/(\d+)/); return m ? m[1] : null; };
		allDefs.forEach((d) => { const n = num(d.label), a = n && att.find((x) => num(x.label) === n && !taken[x.id]); if (a) { man[d.id] = a.id; taken[a.id] = true; } });
		allDefs.filter((d) => !man[d.id]).map((d) => att.filter((a) => !taken[a.id]).map((a) => ({ d, a, k: Math.hypot(a.x - d.x, a.y - d.y) }))).reduce((x, y) => x.concat(y), []).sort((p, q) => p.k - q.k)
			.forEach(({ d, a, k }) => { if (!man[d.id] && !taken[a.id] && k < 45) { man[d.id] = a.id; taken[a.id] = true; } });
		const B = DG_BASKET, dt = 1 / 30, LAG = 0.2, n = Math.ceil(plan.dur / dt) + 1;
		const cur = {}, role0 = {}, off = {}, changed = {};
		defs.forEach((d) => { cur[d.id] = { x: d.x, y: d.y }; });
		let helper = null;
		const ballAt = (st) => st.ball || (st.holder && st.pos[st.holder] ? st.pos[st.holder] : null);
		// The place of defender d at time tt, given the state of the attack (seen a moment late) and the ball now.
		const target = (d, st, late) => {
			const a = man[d.id], A = a && late.pos[a];
			if (st.shotAt != null && st.flight && st.flight.shot) {
				// 10: the nearest defender contests the shot.
				const S = st.pos[st.shooter], near = S && defs.slice().sort((p, q) => Math.hypot(cur[p.id].x - S.x, cur[p.id].y - S.y) - Math.hypot(cur[q.id].x - S.x, cur[q.id].y - S.y))[0];
				if (near && near.id === d.id) { const u = dgUnit(S, B); return { role: 'contest', p: { x: S.x + u.x * 4, y: S.y + u.y * 4 }, v: 55 }; }
			}
			if (st.shotAt != null) {
				// 11: box out (between his man and the basket), then to the ball.
				if (!A) return { role: 'box', p: dgLerp(cur[d.id], B, 0.3), v: 35 };
				const u = dgUnit(A, B), box = { x: A.x + u.x * 4.5, y: A.y + u.y * 4.5 };
				return { role: 'box', p: st.flight ? box : dgLerp(box, B, 0.35), v: 45 };
			}
			// 26 and 28: without a man (man-minder): protect the basket on the line to the ball and slow the ball down;
			// close to the basket he steps up to stop it, the pass then goes to the free player.
			if (!A) {
				const Bl = ballAt(st);
				if (!Bl) return { role: 'free', p: cur[d.id], v: 0 };
				const u = dgUnit(B, Bl);
				return { role: 'basket', p: u.l < 30 ? { x: Bl.x - u.x * 5, y: Bl.y - u.y * 5 } : { x: B.x + u.x * Math.min(14, u.l * 0.4), y: B.y + u.y * Math.min(14, u.l * 0.4) }, v: 50 };
			}
			// 4: close-out while the pass to his man is on its way; stop short so he can still react to a drive.
			if (st.flight && st.flight.to === a) { const u = dgUnit(A, B); return { role: 'closeout', p: { x: A.x + u.x * 7, y: A.y + u.y * 7 }, v: 65 }; }
			// 6: the helper steps into the line of the drive.
			if (helper === d.id && st.holder) { const H = late.pos[st.holder], u = dgUnit(H, B); return { role: 'help', p: { x: H.x + u.x * Math.min(8, u.l * 0.5), y: H.y + u.y * Math.min(8, u.l * 0.5) }, v: 55 }; }
			// 1 and 5: on the ball, between ball and basket (also the short way back when beaten).
			if (st.holder === a) { const u = dgUnit(A, B); return { role: 'ball', p: { x: A.x + u.x * Math.min(8, u.l * 0.45), y: A.y + u.y * Math.min(8, u.l * 0.45) }, v: 42 }; }
			const Bl = ballAt(st);
			if (!Bl) return { role: 'one', p: A, v: 0 };
			const u = dgUnit(A, B);
			// 2: one pass away: a step towards the ball and the basket (the gap). 3 and 8: further away, at the help
			// side between man, ball and basket; a cutting man is followed the same way.
			if (Math.hypot(A.x - Bl.x, A.y - Bl.y) <= 60) { const g = dgLerp(A, Bl, 0.25); return { role: 'one', p: { x: g.x + u.x * 5, y: g.y + u.y * 5 }, v: 42 }; }
			const m = dgLerp(Bl, B, 0.6);
			return { role: 'helpside', p: dgLerp(A, m, 0.5), v: 42 };
		};
		// The attackers without lines still to come play along too (rules 19, 20 and 24): out of the lane during a drive
		// (to the nearest free corner or wing, ready for the kick-out), and after a shot the two nearest crash to the
		// basket while the one furthest away gets back. Each reacts once he can see it: the drive or the shot.
		const later = (a, tt) => plan.steps.some((s) => s.t1 > tt && (s.owner === a || s.to === a || s.from === a));
		const SPOTS = [{ x: 10, y: 14 }, { x: 140, y: 14 }, { x: 22, y: 46 }, { x: 128, y: 46 }, { x: 75, y: 66 }];
		const acur = {}, ahist = [];
		let crash = null;
		const attack = (st, tt) => {
			const out = {};
			att.forEach((a) => {
				if (later(a.id, tt) || (a.id === st.holder && !acur[a.id])) return;
				const c = acur[a.id] || st.pos[a.id];
				let goal = null, v = 40;
				if (st.shotAt != null && tt >= st.shotAt + 0.15) {
					if (!crash) {
						const idle = att.filter((x) => x.id !== st.shooter && !later(x.id, tt)).map((x) => ({ id: x.id, k: Math.hypot((acur[x.id] || st.pos[x.id]).x - B.x, (acur[x.id] || st.pos[x.id]).y - B.y) })).sort((p, q) => p.k - q.k);
						crash = { in: idle.filter((x) => x.k < 50).slice(0, 2).map((x) => x.id), back: idle.length >= 3 && idle[idle.length - 1].k > 35 ? idle[idle.length - 1].id : null };
					}
					if (crash.in.indexOf(a.id) >= 0) { const u = dgUnit(B, c); goal = { x: B.x + u.x * 8, y: Math.max(B.y + 2, B.y + u.y * 8) }; }
					else if (crash.back === a.id) { goal = { x: 75, y: Math.max(c.y, 125) }; v = 45; }
				} else if (st.dribbling != null && st.holder && Math.hypot(st.pos[st.holder].x - B.x, st.pos[st.holder].y - B.y) < 55 && Math.abs(c.x - B.x) < 18 && c.y < 58) {
					const H = st.pos[st.holder], others = att.filter((x) => x.id !== a.id).map((x) => acur[x.id] || st.pos[x.id]);
					goal = SPOTS.filter((p) => Math.hypot(p.x - H.x, p.y - H.y) > 20 && others.every((o) => Math.hypot(o.x - p.x, o.y - p.y) > 12)).sort((p, q) => Math.hypot(p.x - c.x, p.y - c.y) - Math.hypot(q.x - c.x, q.y - c.y))[0] || null;
				}
				if (goal || acur[a.id]) {
					const u = goal ? dgUnit(c, goal) : { l: 0 }, step = Math.min(u.l, v * dt);
					acur[a.id] = u.l > 0.05 ? { x: c.x + u.x * step, y: c.y + u.y * step } : c;
					out[a.id] = acur[a.id];
				}
			});
			return out;
		};
		const ticks = [];
		for (let k = 0; k < n; k++) {
			const tt = k * dt, st = dgAnimState(objs, plan, tt), late = dgAnimState(objs, plan, Math.max(0, tt - LAG));
			const amove = attack(st, tt);
			ahist.push(amove);
			Object.assign(st.pos, amove);
			Object.assign(late.pos, ahist[Math.max(0, k - Math.round(LAG / dt))]);
			// 6 and 7: a helper while a drive has beaten its defender close to the basket; afterwards he recovers.
			const H = st.holder && st.pos[st.holder], dh = H && allDefs.find((d) => man[d.id] === st.holder);
			const dhPos = dh && (cur[dh.id] || st.pos[dh.id]);
			const beaten = H && (!dhPos || Math.hypot(dhPos.x - B.x, dhPos.y - B.y) > Math.hypot(H.x - B.x, H.y - B.y) + 2);
			if (H && st.dribbling != null && beaten && Math.hypot(H.x - B.x, H.y - B.y) < 55) {
				if (!helper) {
					const P = dgLerp(H, B, 0.4);
					const c = defs.filter((d) => !dh || d.id !== dh.id).map((d) => ({ d, k: Math.hypot(cur[d.id].x - P.x, cur[d.id].y - P.y) })).sort((p, q) => p.k - q.k)[0];
					if (c && c.k < 45) helper = c.d.id;
				}
			} else if (!st.dribbling) helper = null;
			const free = helper && man[helper] && st.holder !== man[helper] ? man[helper] : null;
			defs.forEach((d) => {
				const g = target(d, st, late);
				if (k === 0) { role0[d.id] = g.role; off[d.id] = { x: d.x - g.p.x, y: d.y - g.p.y }; }
				if (g.role !== role0[d.id] && changed[d.id] == null) changed[d.id] = tt;
				// His drawn place relative to the rule, fading out once his task changes.
				const fade = changed[d.id] == null ? 1 : Math.max(0, 1 - (tt - changed[d.id]) / 0.6);
				const goal = { x: g.p.x + off[d.id].x * fade, y: g.p.y + off[d.id].y * fade };
				if (tt >= (plan.steps[0] ? plan.steps[0].t0 : 0) && g.v > 0) {
					const c = cur[d.id], u = dgUnit(c, goal), step = Math.min(u.l, g.v * dt);
					if (u.l > 0.05) cur[d.id] = { x: c.x + u.x * step, y: c.y + u.y * step };
				}
				// 9: around a screen (and any other attacker) instead of through him, on the side of the ball.
				att.forEach((a) => {
					if (a.id === man[d.id]) return;
					const S = st.pos[a.id], c = cur[d.id], dd = Math.hypot(c.x - S.x, c.y - S.y);
					if (dd < 6.5) { const u = dd > 0.01 ? { x: (c.x - S.x) / dd, y: (c.y - S.y) / dd } : { x: 0, y: 1 }, push = Math.min(6.5 - dd, 1.6); cur[d.id] = { x: c.x + u.x * push, y: c.y + u.y * push }; }
				});
			});
			const snap = {};
			defs.forEach((d) => { snap[d.id] = { x: cur[d.id].x, y: cur[d.id].y }; });
			Object.keys(amove).forEach((id) => { snap[id] = amove[id]; });
			ticks.push({ pos: snap, free });
		}
		return { dt, ticks };
	}
	const dgAt = (s, f) => {
		const d = f * s.L; let i = 1;
		while (i < s.cum.length - 1 && s.cum[i] < d) i++;
		const a = s.pts[i - 1], b = s.pts[i], seg = (s.cum[i] - s.cum[i - 1]) || 1, r = Math.max(0, Math.min(1, (d - s.cum[i - 1]) / seg));
		return { x: a.x + (b.x - a.x) * r, y: a.y + (b.y - a.y) * r, i };
	};
	/** The objects of a diagram at time t of its plan: players moved, lines drawn so far, the ball. */
	function dgAnimFrame(objects, plan, t) {
		const objs = (objects || []).map((o, i) => Object.assign({ id: 'r' + i }, o));
		const st = dgAnimState(objs, plan, t), pos = st.pos, part = st.part, holder = st.holder, ball = st.ball, dribbling = st.dribbling;
		// The defenders who play along (dgDefense), and the attacker who is free because his defender helps.
		const tick = plan.track && plan.track.ticks[Math.max(0, Math.min(plan.track.ticks.length - 1, Math.round(t / plan.track.dt)))];
		if (tick) Object.keys(tick.pos).forEach((id) => { pos[id] = tick.pos[id]; });
		const out = [];
		if (tick && tick.free && pos[tick.free]) out.push({ kind: 'misc', what: 'text', x: pos[tick.free].x, y: pos[tick.free].y - 8.5, rot: 0, label: __('vrij', 'online-basketball-coach'), color: 'orange', id: 'anim-free' });
		objs.forEach((o) => {
			if (o.kind === 'player') out.push(Object.assign({}, o, pos[o.id]));
			else if (o.kind === 'line') {
				const v = part[o.id];
				if (v === 1 || v === undefined) out.push(o);
				else if (v && v.f > 0.01) {
					const s = plan.steps.find((x) => x.id === o.id), pts = s.pts.slice(0, v.p.i).concat([v.p]);
					if (pts.length > 1) out.push(Object.assign({}, o, { nodes: pts.map((q, k) => ({ t: k ? 'L' : 'M', x: q.x, y: q.y })) }));
				}
			} else if (!(o.what === 'ball' && plan.ball)) out.push(o);
		});
		if (plan.ball) {
			const b = ball || (holder && pos[holder] ? { x: pos[holder].x + 3.6, y: pos[holder].y - 3.6 + (dribbling != null ? 3 * Math.abs(Math.sin(dribbling * 9)) : 0) } : null);
			if (b) out.push({ kind: 'misc', what: 'ball', x: b.x, y: b.y, rot: 0, id: 'anim-ball' });
		}
		return out;
	}
	/** Does this diagram have something to play? */
	const dgPlayable = (dg) => !!(dg && (dg.objects || []).some((o) => o.kind === 'line' && o.nodes && o.nodes.length > 1));

	/** A diagram with a play button: plays the lines in drawn order, then shows the result with "Opnieuw". */
	function DiagramPlay({ value, maxHeight, onZoom, zoomLabel }) {
		const plan = useMemo(() => (dgPlayable(value) ? dgAnimPlan(value.objects) : null), [value]);
		const [t, setT] = useState(null);
		const raf = useRef(0);
		useEffect(() => () => cancelAnimationFrame(raf.current), []);
		useEffect(() => { cancelAnimationFrame(raf.current); setT(null); }, [value]);
		const play = () => {
			cancelAnimationFrame(raf.current);
			const t0 = performance.now();
			const tick = (now) => { const s = (now - t0) / 1000; setT(Math.min(s, plan.dur)); if (s < plan.dur) raf.current = requestAnimationFrame(tick); };
			raf.current = requestAnimationFrame(tick);
		};
		const stop = () => { cancelAnimationFrame(raf.current); setT(null); };
		const running = t != null && plan && t < plan.dur;
		const shown = t != null && plan ? Object.assign({}, value, { objects: dgAnimFrame(value.objects, plan, t) }) : value;
		const svg = h(DiagramSvg, { value: shown, maxHeight });
		return h('div', { className: 'obc-dgplay' },
			onZoom ? h('button', { type: 'button', className: 'obc-dgslider__view', onClick: onZoom, 'aria-label': zoomLabel }, svg) : svg,
			plan && h('button', { type: 'button', className: 'obc-dgplay__btn', onClick: running ? stop : play, 'aria-label': running ? __('Stoppen', 'online-basketball-coach') : t != null ? __('Opnieuw afspelen', 'online-basketball-coach') : __('Diagram afspelen', 'online-basketball-coach') },
				h('span', { 'aria-hidden': 'true' }, running ? '■' : t != null ? '↺' : '▶'), ' ', running ? __('Stop', 'online-basketball-coach') : t != null ? __('Opnieuw', 'online-basketball-coach') : __('Afspelen', 'online-basketball-coach')));
	}

	/** The drawn diagram as a png, for a skill's images. */
	function dgPng(svgEl, vb) {
		return new Promise((resolve, reject) => {
			const c = svgEl.cloneNode(true);
			c.querySelectorAll('[data-ui]').forEach((n) => n.remove());
			c.removeAttribute('style'); c.setAttribute('width', vb[2] * 4); c.setAttribute('height', vb[3] * 4);
			const img = new Image();
			img.onload = () => {
				const sc = 8, cv = document.createElement('canvas'); cv.width = vb[2] * sc; cv.height = vb[3] * sc;
				const x = cv.getContext('2d'); x.fillStyle = '#fff'; x.fillRect(0, 0, cv.width, cv.height); x.drawImage(img, 0, 0, cv.width, cv.height);
				cv.toBlob((b) => (b ? resolve(b) : reject(new Error('png'))), 'image/png');
			};
			img.onerror = () => reject(new Error('svg'));
			img.src = 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent(new XMLSerializer().serializeToString(c));
		});
	}

	/**
	 * Drawing tool for a court, after the club's earlier canvas tool: players (numbers, with ball, filled, defenders,
	 * orange), movement, pass, dribble and screen lines in seven shapes with draggable points, basket, ball, pole, pylon
	 * and text. Drag from the palette or click to place; Ctrl-click selects several; double-click edits a number or text,
	 * or adds text on an empty spot. onSave(value, png) where png() resolves with the drawing as png.
	 */
	/** Diagram templates inside the drawing tool: save the current court, or start from one (own or for all coaches). */
	function DiagramTemplatePanel({ ctx, value, empty, onUse, onClose }) {
		const [s, , set] = useLoad(() => api(ctx.base + '/diagram-templates'), [ctx.clubId]);
		const [name, setName] = useState('');
		const [q, setQ] = useState('');
		const [err, setErr] = useState(null);
		const [notice, setNotice] = useState(null);
		const [busy, setBusy] = useState(false);
		useEffect(() => { const k = (e) => { if (e.key === 'Escape') { e.stopPropagation(); onClose(); } }; window.addEventListener('keydown', k, true); return () => window.removeEventListener('keydown', k, true); }, []);
		const save = () => { setBusy(true); setErr(null); api(ctx.base + '/diagram-templates', { method: 'POST', data: { title: name, diagram: value() } }).then((r) => { setBusy(false); setName(''); setNotice(r.notice); set(r); }, (e) => { setBusy(false); setErr(e); }); };
		const del = (t) => window.confirm(sprintf(__('Sjabloon "%s" verwijderen?', 'online-basketball-coach'), t.title)) && api(ctx.base + '/diagram-templates/' + t.id, { method: 'DELETE' }).then(set, setErr);
		const ren = (t) => { const v = window.prompt(__('Nieuwe naam', 'online-basketball-coach'), t.title); if (v && v.trim() && v.trim() !== t.title) api(ctx.base + '/diagram-templates/' + t.id, { method: 'PATCH', data: { title: v.trim() } }).then(set, setErr); };
		const use = (t) => { if (!empty && !window.confirm(__('Het sjabloon vervangt wat er nu op het veld staat. Doorgaan?', 'online-basketball-coach'))) return; onUse(t.diagram); };
		const d = s.data;
		const term = q.trim().toLowerCase();
		const items = d ? d.items.filter((t) => !term || t.title.toLowerCase().indexOf(term) >= 0) : [];
		const group = (list, title) => list.length > 0 && h('section', { className: 'obc-dtpl__group' },
			h('h3', { className: 'obc-dialog__label' }, title),
			h('div', { className: 'obc-dtpl__grid' }, list.map((t) => h('div', { key: t.id, className: 'obc-dtpl__card' },
				h('button', { type: 'button', className: 'obc-dtpl__pic', onClick: () => use(t), title: sprintf(__('%s gebruiken', 'online-basketball-coach'), t.title) }, h(DiagramSvg, { value: t.diagram, maxHeight: 150 })),
				h('div', { className: 'obc-dtpl__meta' },
					h('strong', null, t.title),
					!t.mine && t.by && h('span', { className: 'obc-muted obc-small' }, t.by)),
				h('div', { className: 'obc-dtpl__acts' },
					h(Btn, { size: 'sm', kind: 'primary', onClick: () => use(t) }, __('Gebruiken', 'online-basketball-coach')),
					t.mine && d.can_edit && h(Btn, { size: 'sm', kind: 'ghost', onClick: () => ren(t) }, __('Naam', 'online-basketball-coach')),
					t.mine && d.can_edit && h(Btn, { size: 'sm', kind: 'ghost', onClick: () => del(t), 'aria-label': sprintf(__('%s verwijderen', 'online-basketball-coach'), t.title) }, '×'))))));
		const central = ctx.club.kind === 'central';
		return h('div', { className: 'obc-dtpl', role: 'dialog', 'aria-modal': 'true', 'aria-label': __('Sjablonen', 'online-basketball-coach') },
			h('div', { className: 'obc-dtpl__box' },
				h('header', { className: 'obc-dtpl__head' }, h('h2', { className: 'obc-dialog__title', style: { fontSize: '20px', flex: 1 } }, __('Sjablonen', 'online-basketball-coach')), h(Btn, { onClick: onClose }, __('Sluiten', 'online-basketball-coach'))),
				h('div', { className: 'obc-dtpl__body' },
					h(ErrorNote, { error: err || s.error, onClose: () => setErr(null) }),
					notice && h(Alert, { tone: 'ok', onClose: () => setNotice(null) }, notice),
					d && d.can_edit && h('form', { className: 'obc-dtpl__save', onSubmit: (e) => { e.preventDefault(); if (name.trim()) save(); } },
						h('div', { style: { flex: 1, minWidth: '200px' } }, h(Field, { label: __('Huidige tekening opslaan als sjabloon', 'online-basketball-coach'), hint: empty ? __('Het veld is nog leeg.', 'online-basketball-coach') : central ? __('Sjablonen die je hier opslaat, zijn er voor alle coaches.', 'online-basketball-coach') : __('Zonder onderlegger en bijschrift. Alleen jij ziet je sjablonen.', 'online-basketball-coach') },
							h('input', { className: 'obc-input', value: name, maxLength: 120, placeholder: __('Bijv. Opstelling 4-out 1-in', 'online-basketball-coach'), disabled: empty, onChange: (e) => setName(e.target.value) }))),
						h(Btn, { kind: 'primary', type: 'submit', disabled: empty || busy || !name.trim() }, busy ? __('Opslaan…', 'online-basketball-coach') : __('Opslaan als sjabloon', 'online-basketball-coach'))),
					!d ? h(Loading) : h(Fragment, null,
						d.items.length > 6 && h('input', { className: 'obc-input', type: 'search', value: q, placeholder: __('Zoek een sjabloon', 'online-basketball-coach'), 'aria-label': __('Zoek een sjabloon', 'online-basketball-coach'), onChange: (e) => setQ(e.target.value) }),
						!d.items.length ? h(Empty, null, __('Nog geen sjablonen. Teken een opstelling en sla hem hierboven op; dan kies je hem bij een volgende oefening of play.', 'online-basketball-coach'))
							: !items.length ? h(Empty, null, __('Geen sjabloon gevonden.', 'online-basketball-coach'))
							: h(Fragment, null,
								group(items.filter((t) => t.mine), central ? __('Voor alle coaches', 'online-basketball-coach') : __('Mijn sjablonen', 'online-basketball-coach')),
								group(items.filter((t) => !t.mine), __('Voor alle coaches', 'online-basketball-coach')))))));
	}

	class DiagramEditor extends wp.element.Component {
		constructor(props) {
			super(props);
			const v = props.value || {};
			this.state = { underlay: v.underlay || null, showUnder: true, caption: v.caption || '', field: dgField(v.field || { size: 'half', margin: false }), objects: (v.objects || []).map((o) => Object.assign({}, o, { id: dgId() })), hist: [], sels: [], editId: null, editPos: null, lineType: 'move', tab: 'players', more: false };
			this.coarse = !!(window.matchMedia && window.matchMedia('(pointer: coarse)').matches);
			this.svgRef = (el) => { this.svg = el; };
			this.wrapRef = (el) => { this.wrap = el; };
			this.labelRef = (el) => { this.labelEl = el; };
		}
		componentDidMount() {
			this.unlock = lockScroll();
			this.onKey = (e) => {
				const tag = (e.target.tagName || '').toLowerCase();
				if (tag === 'input' || tag === 'textarea' || tag === 'select') return;
				if ((e.key === 'Delete' || e.key === 'Backspace') && this.state.sels.length) { e.preventDefault(); this.remove(this.state.sels); }
				else if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'z') { e.preventDefault(); this.undo(); }
				else if (e.key === 'Escape') this.setState({ sels: [], editId: null, more: false });
			};
			window.addEventListener('keydown', this.onKey);
		}
		componentWillUnmount() { window.removeEventListener('keydown', this.onKey); if (this.unlock) this.unlock(); }
		commit(fn, extra) { this.setState((s) => Object.assign({ hist: s.hist.concat([s.objects]).slice(-60), objects: fn(s.objects) }, extra || {})); }
		undo() { this.setState((s) => (s.hist.length ? { objects: s.hist[s.hist.length - 1], hist: s.hist.slice(0, -1), sels: [], editId: null } : null)); }
		remove(ids) { this.commit((objs) => objs.filter((o) => ids.indexOf(o.id) < 0), { sels: [], editId: null }); }
		/** Kleuren per soort (or none): on the selection, or on everything when nothing is selected. */
		autoColors(clear) {
			const sels = this.state.sels;
			this.commit((objs) => objs.map((x) => (!sels.length || sels.indexOf(x.id) >= 0 ? Object.assign({}, x, { color: clear ? '' : dgAuto(x) }) : x)), { more: false });
		}
		update(id, patch, record) {
			if (record === false) this.setState((s) => ({ objects: s.objects.map((o) => (o.id === id ? Object.assign({}, o, patch) : o)) }));
			else this.commit((objs) => objs.map((o) => (o.id === id ? Object.assign({}, o, patch) : o)));
		}
		center() { return this.state.field.size === 'full' ? { x: 75, y: 140 } : { x: 75, y: 75 }; }
		make(spec, c) {
			const id = dgId();
			if (spec.kind === 'player') return { id, kind: 'player', style: spec.style, label: spec.label, x: dgR(c.x), y: dgR(c.y) };
			if (spec.kind === 'misc') return { id, kind: 'misc', what: spec.what, x: dgR(c.x), y: dgR(c.y), rot: 0, label: spec.what === 'text' ? __('Tekst', 'online-basketball-coach') : '' };
			return { id, kind: 'line', type: spec.type, nodes: dgNodes(DG_RAW[spec.shape], 0.25, c.x - 18.75, c.y - 18.75) };
		}
		add(spec, at) {
			const o = this.make(spec, at || this.center()); this.lastEdit = null;
			this.commit((objs) => objs.concat([o]), { sels: [o.id], editId: null });
			if (spec.what === 'text') setTimeout(() => this.beginEdit(o.id, true), 30);
		}
		beginEdit(id, isNew) {
			const o = this.state.objects.find((x) => x.id === id); if (!o || !this.svg || !this.wrap) return;
			const m = this.svg.getScreenCTM(), p = this.svg.createSVGPoint(); p.x = o.x; p.y = o.y;
			const sp = p.matrixTransform(m), r = this.wrap.getBoundingClientRect();
			this.lastEdit = isNew ? id : null; this.drag = null;
			this.setState({ editId: id, sels: [id], editPos: { left: sp.x - r.left, top: sp.y - r.top, scale: m.a } });
		}
		endEdit() {
			const id = this.state.editId; if (!id) return;
			const o = this.state.objects.find((x) => x.id === id);
			if (o && o.kind === 'misc' && !(o.label || '').trim()) this.setState((s) => ({ objects: s.objects.filter((x) => x.id !== id), sels: [], editId: null }));
			else this.setState({ editId: null });
		}
		isDouble(key) { const now = Date.now(), d = this.lastDown; this.lastDown = { key, t: now }; return !!d && d.key === key && now - d.t < 380; }
		pt(e) {
			if (!this.svg) return this.center();
			const p = this.svg.createSVGPoint(); p.x = e.clientX; p.y = e.clientY;
			const r = p.matrixTransform(this.svg.getScreenCTM().inverse()); return { x: r.x, y: r.y };
		}
		bgDown(e) {
			if (this.state.more) this.setState({ more: false });
			if (this.state.editId) { this.endEdit(); return; }
			if (this.isDouble('bg')) { this.lastDown = null; this.add({ kind: 'misc', what: 'text' }, this.pt(e)); return; }
			if (!(e.ctrlKey || e.metaKey || e.shiftKey)) this.setState({ sels: [] });
		}
		startDrag(e, spec) { this.dragSpec = spec; try { e.dataTransfer.setData('text/plain', spec.kind); e.dataTransfer.effectAllowed = 'copy'; } catch (x) { /* old browsers */ } }
		drop(e) { e.preventDefault(); if (!this.dragSpec) return; this.add(this.dragSpec, this.pt(e)); this.dragSpec = null; }
		down(e, t) {
			e.stopPropagation(); e.preventDefault();
			if (this.state.editId) this.endEdit();
			const o = t.mode === 'obj' ? this.state.objects.find((x) => x.id === t.id) : null;
			if (o && (o.kind === 'player' || o.what === 'text') && this.isDouble(t.id)) { this.lastDown = null; this.beginEdit(t.id); return; }
			if (t.mode !== 'obj') this.lastDown = null;
			let sels = this.state.sels;
			if (t.mode === 'obj') {
				if (e.ctrlKey || e.metaKey || e.shiftKey) { if (sels.indexOf(t.id) >= 0) { this.setState({ sels: sels.filter((x) => x !== t.id) }); return; } sels = sels.concat([t.id]); }
				else if (sels.indexOf(t.id) < 0) sels = [t.id];
			}
			if (this.svg && e.pointerId != null) { try { this.svg.setPointerCapture(e.pointerId); } catch (x) { /* ignore */ } }
			this.drag = Object.assign({}, t, { ids: t.mode === 'obj' ? sels : [t.id], start: this.pt(e), snap: this.state.objects, moved: false });
			if (sels.length !== 1 || sels[0] !== this.state.sels[0]) this.lastEdit = null;
			this.setState({ sels });
		}
		move(e) {
			const d = this.drag; if (!d) return;
			const p = this.pt(e), dx = p.x - d.start.x, dy = p.y - d.start.y;
			if (!d.moved && Math.hypot(dx, dy) < 0.4) return;
			d.moved = true;
			this.setState({ objects: d.snap.map((o) => {
				if (d.ids.indexOf(o.id) < 0) return o;
				if (d.mode === 'rot') return Object.assign({}, o, { rot: Math.round((Math.atan2(p.y - o.y, p.x - o.x) * 180 / Math.PI + 90) / 5) * 5 });
				if (d.mode === 'obj') {
					if (o.kind === 'line') return Object.assign({}, o, { nodes: o.nodes.map((n) => Object.assign({}, n, { x: dgR(n.x + dx), y: dgR(n.y + dy) }, n.t === 'Q' ? { cx: dgR(n.cx + dx), cy: dgR(n.cy + dy) } : {})) });
					return Object.assign({}, o, { x: dgR(o.x + dx), y: dgR(o.y + dy) });
				}
				return Object.assign({}, o, { nodes: o.nodes.map((n, i) => (i !== d.idx ? n : d.key === 'c' ? Object.assign({}, n, { cx: dgR(n.cx + dx), cy: dgR(n.cy + dy) }) : Object.assign({}, n, { x: dgR(n.x + dx), y: dgR(n.y + dy) }))) });
			}) });
		}
		up() { const d = this.drag; this.drag = null; if (d && d.moved) this.setState((s) => ({ hist: s.hist.concat([d.snap]).slice(-60) })); }
		handles(o) {
			const out = []; let prev = null; const r = this.coarse ? 3.8 : 2.2;
			o.nodes.forEach((n, i) => {
				if (n.t === 'Q' && prev) {
					out.push(h('polyline', { key: 'g' + i, points: prev.x + ',' + prev.y + ' ' + n.cx + ',' + n.cy + ' ' + n.x + ',' + n.y, fill: 'none', stroke: DG.ACC, strokeWidth: 0.25, strokeDasharray: '1 1', pointerEvents: 'none' }));
					out.push(h('circle', { key: 'c' + i, cx: n.cx, cy: n.cy, r, fill: 'transparent', stroke: DG.ACC, strokeWidth: 0.5, style: { cursor: 'grab' }, onPointerDown: (e) => this.down(e, { mode: 'node', id: o.id, idx: i, key: 'c' }) }));
				}
				out.push(h('rect', { key: 'n' + i, x: n.x - r, y: n.y - r, width: r * 2, height: r * 2, fill: 'transparent', stroke: DG.ACC, strokeWidth: 0.5, style: { cursor: 'grab' }, onPointerDown: (e) => this.down(e, { mode: 'node', id: o.id, idx: i, key: 'a' }) }));
				prev = n;
			});
			return h('g', { key: 'handles', 'data-ui': '1' }, out);
		}
		value() { const s = this.state; return { underlay: s.underlay || undefined, caption: s.caption.trim(), field: s.field, objects: s.objects.map((x) => { const c = Object.assign({}, x); delete c.id; return c; }) }; }
		png() { return new Promise((res, rej) => this.setState({ sels: [], editId: null }, () => dgPng(this.svg, dgBox(this.state.field)).then(res, rej))); }
		download(name, href) { const a = document.createElement('a'); a.download = name; a.href = href; document.body.appendChild(a); a.click(); a.remove(); }
		exportPng() { this.png().then((b) => { const u = URL.createObjectURL(b); this.download('diagram.png', u); setTimeout(() => URL.revokeObjectURL(u), 2000); }, () => {}); }
		exportSvg() {
			this.setState({ sels: [], editId: null }, () => {
				const c = this.svg.cloneNode(true); c.querySelectorAll('[data-ui]').forEach((n) => n.remove()); c.removeAttribute('style');
				this.download('diagram.svg', 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent(new XMLSerializer().serializeToString(c)));
			});
		}
		recognize() {
			const s = this.state;
			if (s.objects.length && !window.confirm(__('De herkende tekening vervangt wat er nu op het veld staat. Doorgaan?', 'online-basketball-coach'))) return;
			this.setState({ reading: true });
			this.props.recognize(s.underlay.src).then((dg) => {
				this.commit(() => (dg.objects || []).map((o) => Object.assign({}, o, { id: dgId() })), { reading: false, sels: [], field: dgField(Object.assign({}, s.field, { size: dg.field.size })), underlay: Object.assign({}, s.underlay, { opacity: 0.35 }) });
			}, (e) => { this.setState({ reading: false }); window.alert((e && e.message) || __('Het herkennen is niet gelukt.', 'online-basketball-coach')); });
		}
		pickUnder(e) {
			const file = e.target.files && e.target.files[0]; e.target.value = '';
			if (!file) return;
			const r = new FileReader();
			r.onload = () => dgImageUrl(r.result).then((src) => this.setState({ underlay: { src, opacity: 0.5, scale: 1, dx: 0, dy: 0 }, showUnder: true }), (x) => window.alert(x.message));
			r.readAsDataURL(file);
		}
		nextLabel(style) {
			const def = style === 'defense';
			const used = this.state.objects.filter((x) => x.kind === 'player' && (x.style === 'defense') === def).map((x) => parseInt(String(x.label).replace(/^X/i, ''), 10)).filter((n) => !isNaN(n));
			let n = 1; while (used.indexOf(n) >= 0) n++;
			return (def ? 'X' : '') + n;
		}
		stage() {
			const s = this.state, f = s.field, vb = dgBox(f), isSel = (id) => s.sels.indexOf(id) >= 0;
			const ev = (o) => ({ onPointerDown: (e) => this.down(e, { mode: 'obj', id: o.id }), style: { cursor: 'move' } });
			const kids = [h('rect', { key: 'bg', x: vb[0], y: vb[1], width: vb[2], height: vb[3], fill: '#fff' })].concat(s.underlay && s.showUnder ? [h('image', Object.assign({ key: 'under', href: s.underlay.src, preserveAspectRatio: 'xMidYMid meet', opacity: s.underlay.opacity || 0.5, pointerEvents: 'none', 'data-ui': '1' }, dgUnder(s.underlay, vb)))] : []).concat([h('g', { key: 'court' }, dgCourt(f))]).concat(dgShapes(s.objects, ev, isSel, (o) => (e) => this.down(e, { mode: 'rot', id: o.id })));
			const line = s.sels.length === 1 && s.objects.find((o) => o.id === s.sels[0] && o.kind === 'line');
			if (line) kids.push(this.handles(line));
			const eo = s.editId && s.objects.find((o) => o.id === s.editId), ep = s.editPos;
			return h('div', { ref: this.wrapRef, className: 'obc-diag__stage' },
				h('svg', { ref: this.svgRef, viewBox: vb.join(' '), xmlns: 'http://www.w3.org/2000/svg', 'aria-label': __('Tekenveld', 'online-basketball-coach'), style: { width: '100%', height: '100%', display: 'block', touchAction: 'none', userSelect: 'none' },
					onPointerDown: (e) => this.bgDown(e), onPointerMove: (e) => this.move(e), onPointerUp: () => this.up(), onPointerCancel: () => this.up(), onDragOver: (e) => e.preventDefault(), onDrop: (e) => this.drop(e) }, kids),
				eo && ep && h('input', {
					key: 'edit', autoFocus: true, value: eo.label || '', 'aria-label': __('Tekst', 'online-basketball-coach'), className: 'obc-diag__edit',
					onFocus: (e) => e.target.select(), onPointerDown: (e) => e.stopPropagation(),
					onChange: (e) => { const rec = this.lastEdit !== eo.id; this.lastEdit = eo.id; this.update(eo.id, { label: e.target.value.slice(0, eo.kind === 'misc' ? 80 : 12) }, rec); },
					onKeyDown: (e) => { if (e.key === 'Enter' || e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); this.endEdit(); } },
					onBlur: () => this.endEdit(),
					style: { left: ep.left, top: ep.top, width: eo.kind === 'misc' ? Math.max(160, (eo.label || '').length * 9 + 30) : 64, fontSize: Math.max(14, (eo.kind === 'misc' ? DG_TEXT : 6) * ep.scale) },
				}));
		}
		render() {
			const s = this.state, f = s.field, p = this.props;
			const setField = (patch) => this.setState((st) => ({ field: Object.assign({}, st.field, patch) }));
			const seg = (on, label, onClick) => h('button', { key: label, type: 'button', className: cx('obc-diag__seg', on && 'is-on'), 'aria-pressed': on, onClick }, label);
			const pal = (spec, content, title, cls) => h('button', { key: title, type: 'button', draggable: true, title, 'aria-label': title, className: cx('obc-diag__pal', cls), onClick: () => this.add(spec), onDragStart: (e) => this.startDrag(e, spec) }, content);
			const sec = (id, title, ...kids) => h('section', { className: cx('obc-diag__sec', s.tab === id && 'is-active'), id: 'obc-diag-' + id, role: 'tabpanel' }, h('h3', { className: 'obc-dialog__label' }, title), ...kids);
			const tabs = [['players', __('Spelers', 'online-basketball-coach')], ['lines', __('Lijnen', 'online-basketball-coach')], ['misc', __('Overig', 'online-basketball-coach')], ['field', __('Veld', 'online-basketball-coach')], ['under', __('Onderlegger', 'online-basketball-coach')]];
			const menuItem = (label, fn) => h('button', { key: label, type: 'button', role: 'menuitem', onClick: () => { this.setState({ more: false }); fn(); } }, label);
			const looks = {
				attack: (t) => t,
				ball: (t) => h('span', { className: 'obc-diag__pc' }, t),
				alt: (t) => h('span', { className: 'obc-diag__pc is-alt' }, t),
				defense: (t) => h('span', { style: { color: DG.DEF, fontSize: '12px' } }, t),
			};
			const prow = ([style, label]) => [h('span', { key: style, className: 'obc-muted obc-small' }, label)]
				.concat([1, 2, 3, 4, 5].map((n) => { const t = (style === 'defense' ? 'X' : '') + n; return pal({ kind: 'player', style, label: t }, looks[style](t), label + ' ' + t); }))
				.concat([pal({ kind: 'player', style, label: this.nextLabel(style) }, '+', sprintf(__('%s: volgende vrije nummer', 'online-basketball-coach'), label), 'is-plus')]);
			const o = s.sels.length === 1 ? s.objects.find((x) => x.id === s.sels[0]) : null;
			const picked = s.objects.filter((x) => s.sels.indexOf(x.id) >= 0);
			const setColor = (id) => this.commit((objs) => objs.map((x) => (s.sels.indexOf(x.id) >= 0 ? Object.assign({}, x, { color: id }) : x)));
			const colorRow = picked.length > 0 && h('div', { className: 'obc-diag__swatches', role: 'group', 'aria-label': __('Kleur', 'online-basketball-coach') }, DG_COLORS.map(([id, label, hex]) => {
				const on = picked.every((x) => (x.color || '') === id);
				return h('button', { key: id || 'std', type: 'button', className: cx('obc-diag__swatch', !id && 'is-std', on && 'is-on'), 'aria-pressed': on, 'aria-label': label, title: label, style: hex ? { background: hex } : undefined, onClick: () => setColor(id) });
			}));
			const colorBlock = colorRow && h(Fragment, null, h('span', { className: 'obc-muted obc-small' }, __('Kleur', 'online-basketball-coach')), colorRow);
			const name = o ? (o.kind === 'player' ? DG_PSTYLES.find((x) => x[0] === o.style)[1] + ' ' + o.label : o.kind === 'line' ? DG_LINES.find((x) => x[0] === o.type)[1] : DG_MISC.find((x) => x[0] === o.what)[1]) : '';
			return h('div', { className: 'obc-diag', role: 'dialog', 'aria-modal': 'true', 'aria-label': __('Diagram tekenen', 'online-basketball-coach') },
				h('header', { className: 'obc-diag__head' },
					h('h2', { className: 'obc-dialog__title', style: { fontSize: '20px' } }, __('Diagram tekenen', 'online-basketball-coach')),
					h('span', { style: { flex: 1 } }),
					h(Btn, { size: 'sm', onClick: () => this.undo(), disabled: !s.hist.length }, __('Ongedaan maken', 'online-basketball-coach')),
					h('span', { className: 'obc-diag__extra' },
						h(Btn, { size: 'sm', onClick: () => this.autoColors() }, __('Kleuren per soort', 'online-basketball-coach')),
						h(Btn, { size: 'sm', onClick: () => this.commit(() => [], { sels: [], editId: null }) }, __('Alles wissen', 'online-basketball-coach')),
						h(Btn, { size: 'sm', onClick: () => this.exportPng() }, 'PNG'),
						h(Btn, { size: 'sm', onClick: () => this.exportSvg() }, 'SVG')),
					h('div', { className: 'obc-diag__more' },
						h(Btn, { size: 'sm', 'aria-haspopup': 'menu', 'aria-expanded': s.more, onClick: () => this.setState({ more: !s.more }) }, __('Meer', 'online-basketball-coach') + ' ▾'),
						s.more && h('div', { className: 'obc-diag__menu', role: 'menu' },
							menuItem(__('Kleuren per soort', 'online-basketball-coach'), () => this.autoColors()),
							menuItem(__('Kleuren weghalen', 'online-basketball-coach'), () => this.autoColors(true)),
							menuItem(__('Alles wissen', 'online-basketball-coach'), () => window.confirm(__('Alles van het veld wissen?', 'online-basketball-coach')) && this.commit(() => [], { sels: [], editId: null })),
							menuItem(__('Downloaden als PNG', 'online-basketball-coach'), () => this.exportPng()),
							menuItem(__('Downloaden als SVG', 'online-basketball-coach'), () => this.exportSvg()),
							p.ctx && menuItem(__('Sjablonen', 'online-basketball-coach'), () => this.setState({ tpl: true })))),
					p.ctx && h('span', { className: 'obc-diag__extra' }, h(Btn, { size: 'sm', onClick: () => this.setState({ tpl: true, more: false }) }, __('Sjablonen', 'online-basketball-coach'))),
					h(Btn, { kind: 'ghost', onClick: p.onCancel }, __('Annuleren', 'online-basketball-coach')),
					h(Btn, { kind: 'primary', disabled: !!p.busy, onClick: () => p.onSave(this.value(), () => this.png()) }, p.busy ? __('Bezig…', 'online-basketball-coach') : __('Opslaan', 'online-basketball-coach'))),
				s.tpl && p.ctx && h(DiagramTemplatePanel, { ctx: p.ctx, empty: !s.objects.length, value: () => this.value(), onClose: () => this.setState({ tpl: false }),
					onUse: (dg) => this.commit(() => (dg.objects || []).map((o) => Object.assign({}, o, { id: dgId() })), { tpl: false, sels: [], editId: null, field: dgField(Object.assign({ size: 'half', margin: false }, dg.field || {})) }) }),
				h('div', { className: 'obc-diag__body' },
					h('aside', { className: 'obc-diag__side' },
						h('div', { className: 'obc-diag__tabs', role: 'tablist' }, tabs.map(([id, label]) => h('button', { key: id, type: 'button', role: 'tab', 'aria-selected': s.tab === id, 'aria-controls': 'obc-diag-' + id, className: cx('obc-diag__tab', s.tab === id && 'is-on'), onClick: () => this.setState({ tab: id }) }, label))),
						sec('field', __('Veld', 'online-basketball-coach'),
							h('div', { className: 'obc-diag__grid2' }, seg(f.size === 'full', __('Heel veld', 'online-basketball-coach'), () => setField({ size: 'full' })), seg(f.size === 'half', __('Halve veld', 'online-basketball-coach'), () => setField({ size: 'half' }))),
							h(Check, { label: __('Out of bounds', 'online-basketball-coach'), checked: f.margin, onChange: (v) => setField({ margin: v }) }),
							DG_LAYERS.map(([id, label]) => h(Check, { key: id, label, checked: id === 'lane' ? f.layers.bucket && f.layers.lane : f.layers[id], disabled: id === 'lane' && !f.layers.bucket, onChange: (v) => setField({ layers: Object.assign({}, f.layers, { [id]: v }) }) }))),
						sec('under', __('Onderlegger', 'online-basketball-coach'),
							s.underlay ? h(Fragment, null,
								h(Check, { label: __('Tonen', 'online-basketball-coach'), checked: s.showUnder, onChange: (v) => this.setState({ showUnder: v }) }),
								[['opacity', __('Zichtbaarheid', 'online-basketball-coach'), 0.1, 1, 0.05], ['scale', __('Grootte', 'online-basketball-coach'), 0.4, 2.5, 0.05], ['dx', __('Links/rechts', 'online-basketball-coach'), -90, 90, 1], ['dy', __('Omhoog/omlaag', 'online-basketball-coach'), -160, 160, 1]].map(([k, label, min, max, step]) => h('label', { key: k, className: 'obc-diag__range' }, h('span', { className: 'obc-small' }, label),
									h('input', { type: 'range', min, max, step, value: s.underlay[k] != null ? s.underlay[k] : (k === 'opacity' ? 0.5 : k === 'scale' ? 1 : 0), onChange: (e) => { const val = +e.target.value; this.setState((st) => ({ underlay: Object.assign({}, st.underlay, { [k]: val }) })); } }))),
								this.props.recognize && h(Btn, { disabled: !!s.reading, onClick: () => this.recognize() }, s.reading ? __('Bezig met herkennen…', 'online-basketball-coach') : __('Spelers en lijnen herkennen', 'online-basketball-coach')),
								this.props.recognize && h('span', { className: 'obc-muted obc-small' }, __('Claude zet de tekening om naar spelers en lijnen. Controleer het resultaat met de onderlegger.', 'online-basketball-coach')),
								h('div', { className: 'obc-diag__grid2' }, h('label', { className: 'obc-diag__seg', style: { display: 'flex', alignItems: 'center', justifyContent: 'center' } }, __('Vervangen', 'online-basketball-coach'), h('input', { type: 'file', accept: 'image/*', hidden: true, onChange: (e) => this.pickUnder(e) })), seg(false, __('Verwijderen', 'online-basketball-coach'), () => window.confirm(__('De onderlegger verwijderen? Doe dit als je klaar bent met overtrekken.', 'online-basketball-coach')) && this.setState({ underlay: null }))))
								: h(Fragment, null,
									h('label', { className: 'obc-diag__seg', style: { display: 'flex', alignItems: 'center', justifyContent: 'center' } }, __('Afbeelding kiezen', 'online-basketball-coach'), h('input', { type: 'file', accept: 'image/*', hidden: true, onChange: (e) => this.pickUnder(e) })),
									h('span', { className: 'obc-muted obc-small' }, __('Een afbeelding van een bestaande tekening, doorzichtig achter het veld, om over te trekken.', 'online-basketball-coach')))),
						sec('players', __('Spelers', 'online-basketball-coach'), h('div', { className: 'obc-diag__players' }, [].concat(...DG_PSTYLES.map(prow)))),
						sec('lines', __('Lijnen', 'online-basketball-coach'),
							h('div', { className: 'obc-diag__grid2' }, DG_LINES.map(([id, label]) => seg(s.lineType === id, label, () => this.setState({ lineType: id })))),
							h('div', { className: 'obc-diag__shapes' }, DG_SHAPES.filter(([id]) => s.lineType !== 'pass' || id === 'straight' || id === 'curve').map(([id, label]) => pal({ kind: 'line', type: s.lineType, shape: id },
								h('svg', { viewBox: '-70 -20 290 190', 'aria-hidden': 'true', style: { width: '100%', height: '100%' } }, h('path', { d: dgPath(dgNodes(DG_RAW[id], 1, 0, 0)), fill: 'none', stroke: 'currentColor', strokeWidth: 1.8, vectorEffect: 'non-scaling-stroke', strokeDasharray: s.lineType === 'pass' ? '5 4' : undefined })), label, 'is-shape')))),
						sec('misc', __('Overig', 'online-basketball-coach'), h('div', { className: 'obc-diag__misc' }, DG_MISC.map(([what, label, icon, fill]) => pal({ kind: 'misc', what },
							h(Fragment, null, h('svg', { viewBox: '-6 -6 12 12', 'aria-hidden': 'true', style: { width: '20px', height: '20px' } }, h('path', { d: icon, fill, stroke: DG.INK, strokeWidth: 0.8, vectorEffect: 'non-scaling-stroke' })), h('span', null, label)), label, 'is-misc')))),
						h('p', { className: 'obc-muted obc-small obc-diag__hint', style: { margin: 0 } }, __('Sleep een element naar het veld, of klik erop om het in het midden te plaatsen.', 'online-basketball-coach'))),
					h('main', { className: 'obc-diag__main' },
						this.stage(),
						h('label', { className: 'obc-field', style: { width: 'min(100%, 560px)' } }, h('span', { className: 'obc-field__label' }, __('Bijschrift', 'online-basketball-coach')),
							h('textarea', { className: 'obc-input', rows: 2, value: s.caption, maxLength: 1000, placeholder: __('Bijv. 1 maakt een drive naar binnen en passt naar de hoek', 'online-basketball-coach'), onChange: (e) => this.setState({ caption: e.target.value }) }))),
					h('aside', { className: cx('obc-diag__side obc-diag__side--right', !s.sels.length && 'is-empty') },
						h('h3', { className: 'obc-dialog__label' }, __('Selectie', 'online-basketball-coach')),
						!s.sels.length && h('p', { className: 'obc-muted', style: { margin: 0 } }, __('Klik op een element om het te selecteren. Versleep het om het te verplaatsen. Bij een lijn versleep je de oranje punten om de vorm aan te passen.', 'online-basketball-coach')),
						s.sels.length > 1 && h(Fragment, null, h('strong', null, sprintf(__('%d elementen geselecteerd', 'online-basketball-coach'), s.sels.length)), h('p', { className: 'obc-muted obc-small', style: { margin: 0 } }, __('Versleep een van de elementen om ze samen te verplaatsen.', 'online-basketball-coach')), colorBlock),
						o && h(Fragment, null,
							h('strong', null, name),
							(o.kind === 'player' || o.what === 'text') && h('label', { className: 'obc-field' }, h('span', { className: 'obc-field__label' }, __('Tekst', 'online-basketball-coach')),
								h('input', { ref: this.labelRef, className: 'obc-input', value: o.label || '', maxLength: o.kind === 'misc' ? 80 : 12, onChange: (e) => { const rec = this.lastEdit !== o.id; this.lastEdit = o.id; this.update(o.id, { label: e.target.value }, rec); } })),
							o.kind === 'player' && h(Fragment, null, h('div', { className: 'obc-diag__grid2' }, DG_PSTYLES.map(([id, label]) => seg(o.style === id, label, () => this.update(o.id, { style: id })))), colorBlock),
							o.kind === 'line' && h(Fragment, null, h('div', { className: 'obc-diag__grid2' }, DG_LINES.map(([id, label]) => seg(o.type === id, label, () => this.update(o.id, { type: id })))), colorBlock),
							o.kind === 'misc' && colorBlock,
							o.kind === 'misc' && o.what !== 'ball' && h('div', { className: 'obc-diag__grid2' }, seg(false, '↺ ' + __('Draaien', 'online-basketball-coach'), () => this.update(o.id, { rot: ((o.rot || 0) - 45) % 360 })), seg(false, '↻ ' + __('Draaien', 'online-basketball-coach'), () => this.update(o.id, { rot: ((o.rot || 0) + 45) % 360 })))),
						s.sels.length > 0 && h(Btn, { kind: 'danger', onClick: () => this.remove(s.sels) }, __('Verwijderen', 'online-basketball-coach')),
						h('div', { className: 'obc-diag__keys obc-small obc-muted' },
							h('span', null, h('strong', null, 'Delete'), ' ', __('verwijdert de selectie', 'online-basketball-coach')),
							h('span', null, h('strong', null, 'Ctrl+Z'), ' ', __('maakt ongedaan', 'online-basketball-coach')),
							h('span', null, h('strong', null, __('Ctrl+klik', 'online-basketball-coach')), ' ', __('selecteert meerdere elementen', 'online-basketball-coach')),
							h('span', null, h('strong', null, __('Dubbelklik', 'online-basketball-coach')), ' ', __('op een speler of tekst om te typen, op een leeg stuk veld voor nieuwe tekst', 'online-basketball-coach'))))));
		}
	}

	/* ---------------- exercises (Masterplan template) ---------------- */

	const EX_COLOR = { attack: '#b44a0f', to_defense: '#6b4c9a', defense: '#015c8c', to_attack: '#2f6e22', all: '#5b6b78' };
	const exPhaseName = (d, k) => (d.phases.find((p) => p.key === k) || {}).name || k;
	const phasePill = (d, k, onClick, tip) => h(onClick ? 'button' : 'span', { type: onClick ? 'button' : undefined, onClick, title: onClick ? (tip || sprintf(__('Alle oefeningen met spelmoment %s', 'online-basketball-coach'), exPhaseName(d, k))) : undefined, style: { fontSize: '11px', fontWeight: 700, color: '#fff', background: EX_COLOR[k] || '#5b6b78', borderRadius: '999px', padding: '2px 9px', whiteSpace: 'nowrap', border: 0, cursor: onClick ? 'pointer' : null, fontFamily: 'inherit', lineHeight: 'inherit' } }, exPhaseName(d, k));

	/** Enlarged image over the page (not a download). Arrows browse, Escape or a click beside the image closes. */
	function ImageZoom({ list, start, onClose }) {
		const [i, setI] = useState(start || 0);
		const n = list.length;
		const go = (step) => setI((x) => (x + step + n) % n);
		const closeRef = useRef(onClose);
		closeRef.current = onClose;
		useEffect(() => {
			const key = (e) => {
				if (e.key === 'Escape') { e.stopPropagation(); e.preventDefault(); closeRef.current(); } else if (n > 1 && e.key === 'ArrowRight') { e.stopPropagation(); go(1); } else if (n > 1 && e.key === 'ArrowLeft') { e.stopPropagation(); go(-1); }
			};
			window.addEventListener('keydown', key, true);
			return () => window.removeEventListener('keydown', key, true);
		}, [n]);
		const btn = { position: 'absolute', top: '50%', transform: 'translateY(-50%)', width: '48px', height: '48px', borderRadius: '50%', border: 0, background: 'rgba(255,255,255,.92)', color: '#111', fontSize: '22px', cursor: 'pointer', display: 'flex', alignItems: 'center', justifyContent: 'center' };
		const el = h('div', { role: 'dialog', 'aria-modal': 'true', 'aria-label': (i + 1) + ' / ' + n, onClick: (e) => { if (e.target === e.currentTarget) onClose(); }, style: { position: 'fixed', inset: 0, zIndex: 100000, background: 'rgba(10,12,14,.88)', display: 'flex', alignItems: 'center', justifyContent: 'center', padding: '56px clamp(10px, 5vw, 72px)' }, className: 'obc-zoombg' },
			typeof list[i] === 'string'
				? h('img', { src: list[i], alt: sprintf(__('Afbeelding %d', 'online-basketball-coach'), i + 1), style: { maxWidth: '100%', maxHeight: '100%', objectFit: 'contain', borderRadius: '6px', background: '#fff', boxShadow: '0 12px 40px rgba(0,0,0,.45)' } })
				// A diagram with its text next to it (below it on a small screen), in a large, calm letter.
				: h('div', { className: cx('obc-zoom', list[i].diagram.caption && 'has-cap') },
					h('div', { className: 'obc-zoom__dg' }, h(DiagramPlay, { key: i, value: list[i].diagram, maxHeight: 'var(--obc-zoom-h)' })),
					list[i].diagram.caption && h('div', { className: 'obc-zoom__cap' },
						n > 1 && h('span', { className: 'obc-zoom__n' }, sprintf(__('Diagram %1$d van %2$d', 'online-basketball-coach'), i + 1, n)),
						h('div', { className: 'obc-wiki', dangerouslySetInnerHTML: { __html: richHtml(list[i].diagram.caption) } }))),
			h('button', { type: 'button', onClick: onClose, 'aria-label': __('Sluiten', 'online-basketball-coach'), style: Object.assign({}, btn, { top: '16px', right: '16px', transform: 'none', width: '40px', height: '40px', fontSize: '20px' }) }, '×'),
			n > 1 && h('button', { type: 'button', className: 'obc-zoomnav', onClick: () => go(-1), 'aria-label': __('Vorige', 'online-basketball-coach'), style: Object.assign({}, btn, { left: '12px' }) }, '‹'),
			n > 1 && h('button', { type: 'button', className: 'obc-zoomnav', onClick: () => go(1), 'aria-label': __('Volgende', 'online-basketball-coach'), style: Object.assign({}, btn, { right: '12px' }) }, '›'),
			n > 1 && h('span', { style: { position: 'absolute', bottom: '18px', left: 0, right: 0, textAlign: 'center', color: '#fff', fontSize: '13px' } }, (i + 1) + ' / ' + n));
		return wp.element.createPortal ? wp.element.createPortal(el, document.body) : el;
	}
	const exSkills = (d, x) => x.skill_ids.map((id) => d.skills.find((s) => s.id === id)).filter(Boolean);
	const exAges = (d, x) => x.category_ids.map((id) => d.categories.find((c) => c.id === id)).filter(Boolean);
	const exLoad = () => '';

	/**
	 * The exercise list is light (no diagrams, no long texts: light = true). This loads the full exercises for the ids
	 * given and returns the list with those items full; items that came full (just saved) are used as they are.
	 */
	function useFullExercises(ctx, d, ids) {
		const [full, setFull] = useState({});
		const need = (ids || []).filter((id, i, a) => id && a.indexOf(id) === i && !full[id] && !(d && d.items.some((x) => x.id === id && !x.light)));
		const key = need.sort((a, b) => a - b).join(',');
		useEffect(() => {
			if (!key) return;
			api(ctx.base + '/exercises?ids=' + key).then((r) => setFull((f) => { const n = Object.assign({}, f); r.items.forEach((x) => { n[x.id] = x; }); return n; }), () => null);
		}, [ctx.clubId, key]);
		if (!d) return d;
		return Object.assign({}, d, { items: d.items.map((x) => (x.light && full[x.id] ? full[x.id] : x)) });
	}

	const exAllTags = (d) => Array.from(new Set([].concat(...d.items.map((x) => x.tags || [])))).sort((a, b) => a.localeCompare(b, LOCALE));
	const exDgN = (x) => (x.light ? x.n_diagrams : (x.diagrams || []).length);
	const exMeta = (x, diagrams) => [exLoad(x), diagrams && exDgN(x) && plural(exDgN(x), __('%d diagram', 'online-basketball-coach'), __('%d diagrammen', 'online-basketball-coach')), (x.images || []).length && plural(x.images.length, __('%d afbeelding', 'online-basketball-coach'), __('%d afbeeldingen', 'online-basketball-coach')), x.videos.length && plural(x.videos.length, __('%d video', 'online-basketball-coach'), __('%d video’s', 'online-basketball-coach'))].filter(Boolean).join(' · ');
	const skillChip = (s, onClick) => h(onClick ? 'button' : 'span', { key: s.id, type: onClick ? 'button' : undefined, onClick, className: 'obc-exchip', title: onClick ? sprintf(__('Oefeningen bij %s', 'online-basketball-coach'), s.title) : undefined },
		h('span', { className: 'obc-exchip__dot', style: { background: s.type ? s.type.color : 'var(--obc-line-2)' } }), s.title);
	const EX_STEPS = [
		['goal', __('Doel', 'online-basketball-coach'), __('Wat moet de speler leren?', 'online-basketball-coach')],
		['phase', __('Spelmoment', 'online-basketball-coach'), __('Welk spelmoment staat centraal?', 'online-basketball-coach')],
		['skills', __('Gekoppelde vaardigheden', 'online-basketball-coach'), __('Welke spelprincipes uit het opleidingsplan worden getraind?', 'online-basketball-coach')],
		['description', __('Beschrijving', 'online-basketball-coach'), __('Aantal spelers, veldgrootte en scoreregels', 'online-basketball-coach')],
		['variation', __('Variatie', 'online-basketball-coach'), __('Hoe maak je de oefening lastiger of makkelijker?', 'online-basketball-coach')],
		['question', __('Decision-making-accent', 'online-basketball-coach'), __('Welke vraag stel je als coach tijdens de oefening?', 'online-basketball-coach')],
	];
	function ExStep({ n, title, hint, children }) {
		return h('section', { className: 'obc-exstep' },
			h('span', { className: cx('obc-exstep__n', !n && 'is-empty'), 'aria-hidden': 'true' }, n || ''),
			h('div', { className: 'obc-exstep__body' }, h('div', null, h('h3', { className: 'obc-dialog__label' }, title), hint && h('span', { className: 'obc-muted obc-small' }, hint)), children));
	}
	const escHtml = (t) => String(t).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
	/** Exercise text as HTML: new texts are HTML from the editor; older ones are plain text with line breaks. */
	const exHtml = (t) => (!t ? '' : /<[a-z][\s\S]*>/i.test(t) ? t : String(t).split(/\n{2,}/).map((p) => '<p>' + escHtml(p).replace(/\n/g, '<br>') + '</p>').join(''));
	/** Html with a bold label before its first paragraph ("Makkelijker: …"); empty without text. */
	const exLabeled = (label, t) => { const x = exHtml(t); if (!exPlain(x)) return ''; const lb = '<strong>' + escHtml(label) + ':</strong> '; return /^\s*<p>/i.test(x) ? x.replace(/^\s*<p>/i, '<p>' + lb) : '<p>' + lb + '</p>' + x; };
	/** How the exercise goes: the set-up and the course, as one text (for lists and prints with one field). */
	const exHow = (x) => exLabeled(__('Opstelling', 'online-basketball-coach'), x.setup) + exHtml(x.description);
	/** Easier, harder and other variants as one text. */
	const exVar = (x) => exLabeled(__('Makkelijker', 'online-basketball-coach'), x.easier) + exLabeled(__('Moeilijker', 'online-basketball-coach'), x.harder) + exHtml(x.variation);
	/** For reading: a paragraph that is only bold text is a heading; leftover page-builder codes go. */
	const readHtml = (t) => exHtml(t).replace(/\[\/?(?:vc|us)_[^\]]*\]/g, '').replace(/<p>\s*(?:<br\s*\/?>\s*)*<(strong|b)>([^<]{1,120})<\/\1>\s*:?\s*(?:<br\s*\/?>\s*)*<\/p>/gi, '<h4>$2</h4>');
	const exPlain = (t) => { if (!t || !/</.test(t)) return t || ''; const d = document.createElement('div'); d.innerHTML = t; return (d.textContent || '').replace(/\s+/g, ' ').trim(); };
	const exText = (t) => (exPlain(t) ? h('div', { className: 'obc-wiki obc-extext', dangerouslySetInnerHTML: { __html: exHtml(t) } }) : h('p', { className: 'obc-muted', style: { margin: 0 } }, __('Niet ingevuld.', 'online-basketball-coach')));
	/** Plain text with "## Kop" and "• punt" lines (pdf import) as HTML. */
	const linesHtml = (text) => String(text || '').split(/\n{2,}/).map((block) => {
		let out = ''; let list = false;
		block.split('\n').forEach((l) => {
			const li = /^• /.test(l);
			if (li && !list) { out += '<ul>'; list = true; }
			if (!li && list) { out += '</ul>'; list = false; }
			out += li ? '<li>' + escHtml(l.slice(2)) + '</li>' : /^## /.test(l) ? '<h3>' + escHtml(l.slice(3)) + '</h3>' : '<p>' + escHtml(l) + '</p>';
		});
		return out + (list ? '</ul>' : '');
	}).join('');

	/** A text with formatting (WYSIWYG). full: also headings, plain text, quote and tables (as in the wiki). */
	function RichField({ label, value, onChange, placeholder, full }) {
		const rt = useRichText();
		useEffect(() => { rt.init(exHtml(value)); }, []);
		const pick = (labels) => rt.baseTools.filter((t) => labels.indexOf(t[0]) >= 0);
		const tools = full ? rt.baseTools.concat([rt.tableTool]) : pick(['B', 'I', __('• Lijst', 'online-basketball-coach'), __('1. Lijst', 'online-basketball-coach'), __('Subkop', 'online-basketball-coach'), __('Link', 'online-basketball-coach')]);
		const sync = () => onChange(rt.html());
		return h('div', { className: cx('obc-field obc-exrich', full && 'obc-exrich--full') },
			h('span', { className: 'obc-field__label' }, label),
			rt.toolbar(tools),
			full && rt.tableBar,
			h('div', { onInput: sync, onBlur: sync, onClick: full ? sync : undefined, 'data-placeholder': placeholder }, rt.box(label)));
	}

	/** Search-as-you-type picker: type a few letters, pick with click or Enter. items: [{id, title, meta?, text?}]. */
	function SearchPick({ items, exclude, onPick, placeholder, label }) {
		const [q, setQ] = useState('');
		const [open, setOpen] = useState(false);
		const [hi, setHi] = useState(0);
		const ref = useRef(null);
		useEffect(() => {
			if (!open) return undefined;
			const out = (e) => { if (ref.current && !ref.current.contains(e.target)) setOpen(false); };
			document.addEventListener('mousedown', out);
			return () => document.removeEventListener('mousedown', out);
		}, [open]);
		const words = q.trim().toLowerCase().split(/\s+/).filter(Boolean);
		const pool = items.filter((x) => !(exclude || []).includes(x.id));
		const hits = pool.filter((x) => { const t = (x.title + ' ' + (x.text || '')).toLowerCase(); return words.every((w) => t.indexOf(w) >= 0); })
			.sort((a, b) => (words.length ? (a.title.toLowerCase().indexOf(words[0]) === 0 ? 0 : 1) - (b.title.toLowerCase().indexOf(words[0]) === 0 ? 0 : 1) : 0) || a.title.localeCompare(b.title, LOCALE))
			.slice(0, 40);
		const pick = (x) => { onPick(x); setQ(''); setHi(0); };
		const key = (e) => {
			if (e.key === 'ArrowDown') { e.preventDefault(); setOpen(true); setHi(Math.min(hits.length - 1, hi + 1)); }
			else if (e.key === 'ArrowUp') { e.preventDefault(); setHi(Math.max(0, hi - 1)); }
			else if (e.key === 'Enter') { e.preventDefault(); if (hits[hi]) pick(hits[hi]); }
			else if (e.key === 'Escape') { if (open) { e.stopPropagation(); setOpen(false); } }
		};
		return h('div', { className: 'obc-spick', ref },
			h('input', { className: 'obc-input', type: 'search', value: q, placeholder, 'aria-label': label || placeholder, role: 'combobox', 'aria-expanded': open, autoComplete: 'off',
				onFocus: () => setOpen(true), onChange: (e) => { setQ(e.target.value); setOpen(true); setHi(0); }, onKeyDown: key }),
			open && h('ul', { className: 'obc-spick__list', role: 'listbox' },
				hits.length ? hits.map((x, i) => h('li', { key: x.id, role: 'option', 'aria-selected': i === hi, className: cx('obc-spick__item', i === hi && 'is-hi'), onMouseEnter: () => setHi(i), onMouseDown: (e) => { e.preventDefault(); pick(x); } },
					h('span', { className: 'obc-spick__title' }, x.title), x.meta && h('span', { className: 'obc-spick__meta' }, x.meta)))
					: h('li', { className: 'obc-spick__empty' }, pool.length ? __('Niets gevonden.', 'online-basketball-coach') : __('Alles is al gekoppeld.', 'online-basketball-coach')),
				hits.length === 40 && h('li', { className: 'obc-spick__empty' }, __('Typ verder om te zoeken.', 'online-basketball-coach'))));
	}

	/** From an exercise: which plays of your teams use it; link or unlink with one tick. */
	function ExercisePlays({ ctx, item, onOpen }) {
		const [s, , set] = useLoad(() => api(ctx.base + '/playbook/links' + qs({ exercise_id: item.id })), [ctx.clubId, item.id]);
		if (!s.data || !s.data.teams.length) return null;
		const linked = [].concat(...s.data.teams.map((t) => t.plays.filter((p) => p.linked).map((p) => Object.assign({ team: t.name }, p))));
		const can = s.data.teams.some((t) => t.can_edit);
		return h('section', { className: 'obc-exview__sec' },
			h('h3', { className: 'obc-dialog__label' }, __('Playbook', 'online-basketball-coach')),
			linked.length ? h('div', { className: 'obc-exchips' }, linked.map((p) => h('span', { key: p.id, className: 'obc-exchip', title: p.category }, p.title + ' · ' + p.team))) : h('span', { className: 'obc-muted obc-small' }, __('Nog niet gekoppeld aan een play.', 'online-basketball-coach')),
			can && h('div', null, h(Btn, { size: 'sm', onClick: () => onOpen(s.data, set) }, __('Aan playbook koppelen', 'online-basketball-coach'))));
	}

	function PlayLinkDialog({ ctx, item, data, onChange, onClose }) {
		const [d, setD] = useState(data);
		const [q, setQ] = useState('');
		const [err, setErr] = useState(null);
		const [busy, setBusy] = useState(0);
		const toggle = (p, on) => { setBusy(p.id); setErr(null); api(ctx.base + '/playbook/plays/' + p.id + '/exercise', { method: 'POST', data: { exercise_id: item.id, on } }).then((r) => { setBusy(0); setD(r); onChange(r); }, (e) => { setBusy(0); setErr(e); }); };
		const term = q.trim().toLowerCase();
		const teams = d.teams.filter((t) => t.can_edit);
		return h(Dialog, { title: __('Aan playbook koppelen', 'online-basketball-coach'), eyebrow: h('span', { className: 'obc-muted obc-small' }, item.title), narrow: true, onClose,
			foot: h(Fragment, null, h('span', { style: { flex: 1 } }), h(Btn, { kind: 'primary', onClick: onClose }, __('Klaar', 'online-basketball-coach'))) },
			h('div', { className: 'obc-dialog__body obc-dialog__body--single' }, h('div', { className: 'obc-stack' },
				h('p', { className: 'obc-hint', style: { margin: 0 } }, __('Vink de plays aan die je met deze oefening inoefent. Bij Aan training toevoegen van een play komt de oefening mee.', 'online-basketball-coach')),
				h(ErrorNote, { error: err, onClose: () => setErr(null) }),
				h('input', { className: 'obc-input', type: 'search', value: q, placeholder: __('Zoek een play', 'online-basketball-coach'), 'aria-label': __('Zoek een play', 'online-basketball-coach'), onChange: (e) => setQ(e.target.value), autoFocus: true }),
				teams.map((t) => {
					const plays = t.plays.filter((p) => !term || (p.title + ' ' + p.category).toLowerCase().indexOf(term) >= 0);
					return h('div', { key: t.id, className: 'obc-stack', style: { gap: '6px' } },
						h('strong', null, sprintf(__('Playbook %s', 'online-basketball-coach'), t.name)),
						!t.plays.length ? h('span', { className: 'obc-muted obc-small' }, __('Nog geen plays. Maak ze onder Playbooks.', 'online-basketball-coach'), ' ', h('a', { href: '#/playbook', onClick: onClose }, __('Naar Playbooks →', 'online-basketball-coach')))
							: !plays.length ? h('span', { className: 'obc-muted obc-small' }, __('Geen play gevonden.', 'online-basketball-coach'))
							: h('div', { className: 'obc-playlinks' }, plays.map((p) => h('label', { key: p.id, className: cx('obc-playlink', p.linked && 'is-on') },
								h('input', { type: 'checkbox', checked: p.linked, disabled: busy === p.id, onChange: (e) => toggle(p, e.target.checked) }),
								h('span', { className: 'obc-playlink__title' }, p.title),
								h('span', { className: 'obc-muted obc-small' }, [p.category, plural(p.count, __('%d oefening', 'online-basketball-coach'), __('%d oefeningen', 'online-basketball-coach'))].filter(Boolean).join(' · '))))));
				}))));
	}

	/** Site administrator, central bank: every tag with its number of exercises; rename (also to merge) or delete. */
	function ExerciseTags({ ctx, onClose, onBank }) {
		const [s, , set] = useLoad(() => api(ctx.base + '/exercises/tags'), [ctx.clubId]);
		const [q, setQ] = useState('');
		const [edit, setEdit] = useState(null);
		const [val, setVal] = useState('');
		const [busy, setBusy] = useState(false);
		const [err, setErr] = useState(null);
		const [notice, setNotice] = useState(null);
		const run = (data) => { setBusy(true); setErr(null); api(ctx.base + '/exercises/tags', { method: 'POST', data }).then((r) => { setBusy(false); setEdit(null); setNotice(r.notice); set({ items: r.items }); onBank(r.bank); }, (e) => { setBusy(false); setErr(e); }); };
		const items = s.data ? s.data.items : [];
		const find = (t) => items.find((x) => x.tag.toLowerCase() === t.trim().replace(/^#/, '').toLowerCase());
		const rename = (x) => {
			const to = val.trim().replace(/^#/, '');
			if (!to || to === x.tag) { setEdit(null); return; }
			const other = find(to);
			if (other && other.tag.toLowerCase() !== x.tag.toLowerCase() && !window.confirm(sprintf(__('De tag "%1$s" bestaat al. "%2$s" samenvoegen met "%1$s"?', 'online-basketball-coach'), other.tag, x.tag))) return;
			run({ action: 'rename', from: x.tag, to });
		};
		const del = (x) => window.confirm(sprintf(__('Tag "%1$s" verwijderen bij %2$d oefeningen? De oefeningen blijven.', 'online-basketball-coach'), x.tag, x.count)) && run({ action: 'delete', from: x.tag });
		const term = q.trim().toLowerCase().replace(/^#/, '');
		const rows = items.filter((x) => !term || x.tag.toLowerCase().indexOf(term) >= 0);
		return h(Dialog, { title: __('Tags beheren', 'online-basketball-coach'), eyebrow: h('span', { className: 'obc-muted obc-small' }, __('Oefeningenbank', 'online-basketball-coach')), narrow: true, onClose,
			foot: h(Fragment, null, h('span', { style: { flex: 1 } }), h(Btn, { kind: 'primary', onClick: onClose }, __('Klaar', 'online-basketball-coach'))) },
			h('div', { className: 'obc-dialog__body obc-dialog__body--single' }, h('div', { className: 'obc-stack' },
				h('p', { className: 'obc-hint', style: { margin: 0 } }, __('Tags gelden voor de oefeningen in de bank. Hernoem een tag naar een bestaande tag om ze samen te voegen. Coaches zien de wijziging direct.', 'online-basketball-coach')),
				notice && h(Alert, { tone: 'ok', onClose: () => setNotice(null) }, notice),
				h(ErrorNote, { error: err || s.error, onClose: () => setErr(null) }),
				!s.data ? h(Loading) : h(Fragment, null,
					h('input', { className: 'obc-input', type: 'search', value: q, placeholder: sprintf(__('Zoek in %d tags', 'online-basketball-coach'), items.length), 'aria-label': __('Zoek een tag', 'online-basketball-coach'), onChange: (e) => setQ(e.target.value) }),
					rows.length ? h('ul', { className: 'obc-tagadmin' }, rows.map((x) => h('li', { key: x.tag, className: 'obc-tagadmin__row' },
						edit === x.tag
							? h('form', { className: 'obc-tagadmin__form', onSubmit: (e) => { e.preventDefault(); rename(x); } },
								h('input', { className: 'obc-input', value: val, autoFocus: true, maxLength: 60, 'aria-label': sprintf(__('Nieuwe naam voor %s', 'online-basketball-coach'), x.tag), onChange: (e) => setVal(e.target.value), onKeyDown: (e) => { if (e.key === 'Escape') { e.stopPropagation(); setEdit(null); } } }),
								h(Btn, { size: 'sm', kind: 'primary', type: 'submit', disabled: busy }, __('Opslaan', 'online-basketball-coach')),
								h(Btn, { size: 'sm', kind: 'ghost', onClick: () => setEdit(null) }, __('Annuleren', 'online-basketball-coach')))
							: h(Fragment, null,
								h('span', { className: 'obc-exchip' }, '#' + x.tag),
								h('span', { className: 'obc-muted obc-small', style: { flex: 1 } }, plural(x.count, __('%d oefening', 'online-basketball-coach'), __('%d oefeningen', 'online-basketball-coach'))),
								h(Btn, { size: 'sm', kind: 'ghost', disabled: busy, onClick: () => { setEdit(x.tag); setVal(x.tag); } }, __('Hernoemen', 'online-basketball-coach')),
								h(Btn, { size: 'sm', kind: 'danger', disabled: busy, onClick: () => del(x) }, __('Verwijderen', 'online-basketball-coach'))))))
						: h(Empty, null, items.length ? __('Geen tag gevonden.', 'online-basketball-coach') : __('De oefeningen in de bank hebben nog geen tags.', 'online-basketball-coach'))))));
	}

	function DiagramGrid({ list, onEdit, onRemove, source, zoomable }) {
		const [zoom, setZoom] = useState(null);
		return h('div', { className: 'obc-exdiagrams' }, list.map((dg, i) => h('figure', { key: i, className: 'obc-exdiagram' },
			zoomable ? h('button', { type: 'button', onClick: () => setZoom(i), 'aria-label': sprintf(__('Diagram %d vergroten', 'online-basketball-coach'), i + 1), style: { padding: 0, border: 0, background: 'none', cursor: 'zoom-in', display: 'block', width: '100%' } }, h(DiagramSvg, { value: dg })) : h(DiagramSvg, { value: dg }),
			(dg.caption || source || onEdit) && h('figcaption', { className: onEdit || onRemove ? 'has-acts' : undefined },
				h('span', { style: { flex: 1, minWidth: 0 } }, dg.caption || (onEdit ? h('span', { className: 'obc-muted' }, __('Zonder bijschrift', 'online-basketball-coach')) : null), source && h('span', { className: 'obc-muted obc-small', style: { display: 'block' } }, source(dg, i))),
				(onEdit || onRemove) && h('span', { className: 'obc-exdiagram__acts' },
					onEdit && h('button', { type: 'button', className: 'obc-linkbtn', onClick: () => onEdit(i) }, __('Tekenen', 'online-basketball-coach')),
					onRemove && h('button', { type: 'button', className: 'obc-linkbtn', style: { color: 'var(--obc-muted)' }, onClick: () => window.confirm(__('Dit diagram verwijderen?', 'online-basketball-coach')) && onRemove(i) }, __('Verwijderen', 'online-basketball-coach')))))),
			zoom != null && h(ImageZoom, { list: list.map((dg) => ({ diagram: dg })), start: zoom, onClose: () => setZoom(null) }));
	}

	/** A caption as html: rich text as it is, plain text escaped with its line breaks. */
	function richHtml(t) { const v = String(t || ''); return /<[a-z]|&[a-z#0-9]+;/i.test(v) ? v : v.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/\n/g, '<br>'); }

	/**
	 * Diagrams one at a time, as a slider: arrows beside the drawing, dots and a count below, its caption with it. Arrow
	 * keys when it has focus and a swipe on a phone move on; a click on the drawing enlarges it.
	 */
	function DiagramSlider({ list }) {
		const [i, setI] = useState(0);
		const [zoom, setZoom] = useState(null);
		const touch = useRef(null);
		const n = list.length;
		const cur = Math.min(i, n - 1);
		const go = (d) => setI((x) => Math.max(0, Math.min(n - 1, x + d)));
		const dg = list[cur];
		return h('div', {
			className: 'obc-dgslider', role: 'group', 'aria-roledescription': __('diagrammen', 'online-basketball-coach'), 'aria-label': n > 1 ? sprintf(__('Diagram %1$d van %2$d', 'online-basketball-coach'), cur + 1, n) : __('Diagram', 'online-basketball-coach'), tabIndex: n > 1 ? 0 : undefined,
			onKeyDown: (e) => { if (e.target !== e.currentTarget) return; if (e.key === 'ArrowRight') { e.preventDefault(); go(1); } else if (e.key === 'ArrowLeft') { e.preventDefault(); go(-1); } },
			onTouchStart: (e) => { touch.current = e.touches[0].clientX; },
			onTouchEnd: (e) => { if (touch.current == null) return; const dx = e.changedTouches[0].clientX - touch.current; touch.current = null; if (Math.abs(dx) > 40) go(dx < 0 ? 1 : -1); },
		},
			h('div', { className: 'obc-dgslider__stage' },
				h(DiagramPlay, { key: cur, value: dg, onZoom: () => setZoom(cur), zoomLabel: sprintf(__('Diagram %d vergroten', 'online-basketball-coach'), cur + 1) }),
				n > 1 && h('button', { type: 'button', className: 'obc-dgslider__nav is-prev', disabled: cur === 0, onClick: () => go(-1), 'aria-label': __('Vorig diagram', 'online-basketball-coach') }, h('span', { 'aria-hidden': 'true' }, '‹')),
				n > 1 && h('button', { type: 'button', className: 'obc-dgslider__nav is-next', disabled: cur === n - 1, onClick: () => go(1), 'aria-label': __('Volgend diagram', 'online-basketball-coach') }, h('span', { 'aria-hidden': 'true' }, '›'))),
			(n > 1 || dg.caption) && h('div', { className: 'obc-dgslider__foot' },
				n > 1 && h('span', { className: 'obc-dgslider__count', 'aria-live': 'polite' }, sprintf(__('%1$d / %2$d', 'online-basketball-coach'), cur + 1, n)),
				dg.caption && h('span', { className: 'obc-wiki obc-caption obc-dgslider__cap', dangerouslySetInnerHTML: { __html: richHtml(dg.caption) } })),
			n > 1 && h('div', { className: 'obc-dgslider__dots' }, list.map((x, k) => h('button', { key: k, type: 'button', className: cx('obc-dgslider__dot', k === cur && 'is-on'), 'aria-label': sprintf(__('Naar diagram %d', 'online-basketball-coach'), k + 1), 'aria-current': k === cur ? 'true' : undefined, onClick: () => setI(k) }))),
			zoom != null && h(ImageZoom, { list: list.map((x) => ({ diagram: x })), start: zoom, onClose: () => setZoom(null) }));
	}

	/** Reading an exercise: the six steps of the template, learning effect, age, diagrams and videos. */
	/** onCopy: open the editor with a copy; addable: offer adding the exercise to a training; onDelete: TC removes a shared exercise of someone else. */
	function ExerciseView({ ctx, d, item, onClose, onEdit, onSkill, onTag, onCopy, onDelete, addable }) {
		const [print, setPrint] = useState(false);
		const [adding, setAdding] = useState(false);
		const [zoom, setZoom] = useState(null);
		const [info, setInfo] = useState(false);
		const [pbLink, setPbLink] = useState(null);
		const ph = d.phases.find((p) => p.key === item.phase);
		const toPhase = ph && ph.core ? () => setInfo(!info) : null;
		const ages = exAges(d, item);
		const videos = item.videos.map((v) => ({ kind: 'video', url: v.url, embed: v.embed, host: v.host }));
		if (print) return h(ExercisePrint, { ctx, d, item, onClose: () => setPrint(false) });
		if (adding) return h(ExerciseToTraining, { ctx, item, onClose: () => setAdding(false) });
		if (pbLink) return h(PlayLinkDialog, { ctx, item, data: pbLink.data, onChange: pbLink.set, onClose: () => setPbLink(null) });
		const exSec = (k, label) => exPlain(item[k]) ? h('section', { key: k, className: 'obc-exview__sec' }, h('h3', { className: 'obc-dialog__label' }, label), k === 'question' ? h('div', { className: 'obc-exquestion obc-wiki', dangerouslySetInnerHTML: { __html: readHtml(item[k]) } }) : exText(item[k])) : null;
		return h(Dialog, {
			title: item.title, onClose,
			eyebrow: h('span', { style: { display: 'flex', gap: '8px', alignItems: 'center', flexWrap: 'wrap' } }, phasePill(d, item.phase, toPhase, __('Uitleg bij dit spelmoment', 'online-basketball-coach')), ages.length > 0 && h('span', { className: 'obc-muted obc-small' }, ages.map((c) => c.name).join(', ')), exLoad(item) && h('span', { className: 'obc-muted obc-small' }, exLoad(item)), item.author && h('span', { className: 'obc-muted obc-small' }, sprintf(__('door %s', 'online-basketball-coach'), item.author)), item.shared === false && h(Badge, null, __('Niet gedeeld', 'online-basketball-coach'))),
			foot: h(Fragment, null,
				onEdit && item.can_edit && h(Btn, { kind: 'primary', onClick: onEdit }, __('Bewerken', 'online-basketball-coach')),
				addable && d.can_edit && h(Btn, { kind: item.can_edit ? 'secondary' : 'primary', onClick: () => setAdding(true) }, __('Aan training toevoegen', 'online-basketball-coach')),
				onCopy && d.can_edit && h(Btn, { onClick: onCopy, title: item.can_edit ? null : item.locked || item.source === 'central' ? __('Deze oefening beheert de sitebeheerder. Maak een kopie als je een eigen versie wilt.', 'online-basketball-coach') : __('Een oefening van een ander pas je niet aan. Maak een kopie en pas die aan.', 'online-basketball-coach') }, d.is_central && !item.can_edit ? __('Opnemen in centrale bank', 'online-basketball-coach') : __('Kopiëren', 'online-basketball-coach')),
				CFG.demo ? demoPdf(__('PDF / afdrukken', 'online-basketball-coach')) : h(Btn, { onClick: () => setPrint(true) }, __('PDF / afdrukken', 'online-basketball-coach')),
				h('span', { style: { flex: 1 } }),
				onDelete && !item.can_edit && item.can_delete && h(Btn, { kind: 'danger', onClick: onDelete }, __('Verwijderen', 'online-basketball-coach')),
				h(Btn, { onClick: onClose }, __('Sluiten', 'online-basketball-coach'))),
		},
			h('div', { className: 'obc-dialog__body obc-dialog__body--single' },
				info && ph && ph.core && h('section', { 'aria-label': sprintf(__('Uitleg spelmoment %s', 'online-basketball-coach'), ph.name), style: { background: 'var(--obc-tint)', borderRadius: '10px', padding: '14px 16px', marginBottom: '18px', display: 'flex', flexDirection: 'column', gap: '10px' } },
					h('div', { style: { display: 'flex', alignItems: 'center', gap: '10px' } }, phasePill(d, item.phase), h('strong', { style: { flex: 1 } }, ph.name), h('button', { type: 'button', className: 'obc-iconbtn', onClick: () => setInfo(false), 'aria-label': __('Uitleg sluiten', 'online-basketball-coach') }, '×')),
					h('div', { style: { display: 'flex', flexDirection: 'column', gap: '2px' } }, h('span', { className: 'obc-muted obc-small' }, __('Kern van het moment', 'online-basketball-coach')), h('span', { style: { fontSize: '16px', fontWeight: 600 } }, ph.core)),
					h('div', { style: { display: 'flex', flexDirection: 'column', gap: '6px' } }, h('span', { className: 'obc-muted obc-small' }, __('Spelprincipes', 'online-basketball-coach')),
						h('div', { style: { display: 'flex', gap: '6px', flexWrap: 'wrap' } }, ph.principles.map((p) => h('span', { key: p, style: { background: 'var(--obc-surface, #fff)', border: '1px solid var(--obc-line-2)', borderRadius: '999px', padding: '3px 10px', fontSize: '13px' } }, p)))),
					h('span', { className: 'obc-muted obc-small' }, __('Bron: Masterplan Spelersontwikkeling Basketbal Nederland, hoofdstuk 2.', 'online-basketball-coach'))),
				// Two columns: the text on the left, the drawings, pictures and videos beside it (one column on a phone).
				h('div', { className: cx('obc-exview', !(d.diagrams && item.diagrams.length) && !item.images.length && !videos.length && 'obc-exview--single') },
					h('div', { className: 'obc-exview__text' },
						// 1. Why: the goal and the intended learning effect, side by side.
						exSec('situation', __('Wedstrijdsituatie', 'online-basketball-coach')),
						exPlain(item.goal) && exSec('goal', __('Doel', 'online-basketball-coach')),
						// 2. How: the set-up and course, easier and harder, what you coach on and the coach question.
						[['setup', __('Opstelling', 'online-basketball-coach')], ['description', __('Uitvoering', 'online-basketball-coach')]].map(([k, label]) => exSec(k, label)),
						(exPlain(item.easier) || exPlain(item.harder)) && h('div', { className: 'obc-exview__why' }, [['easier', __('Makkelijker', 'online-basketball-coach')], ['harder', __('Moeilijker', 'online-basketball-coach')]].map(([k, label]) => exSec(k, label))),
						[['variation', __('Variatie', 'online-basketball-coach')], ['coaching', __('Coachingspunten', 'online-basketball-coach')], ['question', __('Decision-making accent', 'online-basketball-coach')]].map(([k, label]) => exSec(k, label)),
						!exPlain(item.goal) && !exPlain(item.description) && h('p', { className: 'obc-muted', style: { margin: 0 } }, __('Nog geen beschrijving.', 'online-basketball-coach')),
						exSkills(d, item).length > 0 && h('div', { className: 'obc-exchips' }, exSkills(d, item).map((sk) => skillChip(sk, onSkill ? () => onSkill(sk.id) : null))),
						(item.tags || []).length > 0 && h('div', { style: { display: 'flex', gap: '6px', flexWrap: 'wrap' } }, item.tags.map((t) => h(onTag ? 'button' : 'span', { key: t, type: onTag ? 'button' : undefined, className: 'obc-exchip', onClick: onTag ? () => onTag(t) : undefined, title: onTag ? sprintf(__('Oefeningen met tag %s', 'online-basketball-coach'), t) : undefined }, '#' + t))),
						addable && ctx.club.kind !== 'central' && d.diagrams && h(ExercisePlays, { ctx, item, onOpen: (data, set) => setPbLink({ data, set }) })),
					h('div', { className: 'obc-exview__media' },
						d.diagrams && item.diagrams.length > 0 && h('section', { className: 'obc-exview__sec' }, h('h3', { className: 'obc-dialog__label' }, item.diagrams.length === 1 ? __('Diagram', 'online-basketball-coach') : __('Diagrammen', 'online-basketball-coach')), h(DiagramSlider, { list: item.diagrams })),
						item.images.length > 0 && h('section', { className: 'obc-exview__sec' }, h('h3', { className: 'obc-dialog__label' }, __('Afbeeldingen', 'online-basketball-coach')), h('div', { className: 'obc-eximgs' }, item.images.map((x, i) => h('button', { key: x.n, type: 'button', className: 'obc-eximg', onClick: () => setZoom(i), 'aria-label': sprintf(__('Afbeelding %d vergroten', 'online-basketball-coach'), i + 1) }, h('img', { src: x.url, alt: '' }))))),
						zoom != null && h(ImageZoom, { list: item.images.map((x) => x.url), start: zoom, onClose: () => setZoom(null) }),
						videos.length > 0 && h('section', { className: 'obc-exview__sec' }, h('h3', { className: 'obc-dialog__label' }, __('Video’s', 'online-basketball-coach')), h(SkillMediaList, { media: videos }))))));
	}


	/**
	 * Browser print → pdf without the browser's own header and footer (link, date, page title): a page that declares
	 * margin boxes gets none from Chrome and Edge. We put the page number bottom right (and, with a top margin, the club
	 * top right). margin: the @page margin, classes: body classes while printing, title: the pdf's file name.
	 */
	function printPage({ title, classes, margin, club, numbers }) {
		const font = 'font: 8.5pt Inter, Arial, sans-serif; color: #5b6b78;';
		const q = (t) => '"' + String(t || '').replace(/["\\]/g, '') + '"';
		const m = margin || '12mm 14mm 12mm';
		const side = (m.split(/\s+/)[1] || m.split(/\s+/)[0]) === '0' ? ' padding-right: 14mm;' : '';
		const boxes = (numbers === false ? '' : '@bottom-right { content: counter(page) " / " counter(pages); ' + font + ' vertical-align: top;' + side + ' }')
			+ (club && club.name && !/^0/.test(m) ? '@top-right { content: ' + q(club.name) + '; ' + font + ' vertical-align: bottom; }' : '');
		const css = document.createElement('style'); css.textContent = '@page { size: A4; margin: ' + m + '; ' + boxes + ' }'; document.head.appendChild(css);
		const old = document.title; if (title) document.title = title;
		const cls = classes || ['obc-print-ex'];
		cls.forEach((c) => document.body.classList.add(c));
		const done = () => { cls.forEach((c) => document.body.classList.remove(c)); css.remove(); document.title = old; window.removeEventListener('afterprint', done); };
		window.addEventListener('afterprint', done); window.print();
	}
	/** The logo on a print: the workspace's, else the site's, else Online Basketball Coach, so every pdf has one. */
	function printLogo(club) {
		const src = (club && club.logo_url) || CFG.logo || (APP_DIR && APP_DIR + 'logo-print.svg');
		return src ? h('img', { src, alt: '', className: (club && club.logo_url) || CFG.logo ? null : 'is-portal' }) : null;
	}

	/** Print view of one exercise (browser print → pdf), with the club logo; no video links. */
	function ExercisePrint({ ctx, d, item, onClose }) {
		useEffect(() => {
			const key = (e) => { if (e.key === 'Escape') onClose(); };
			document.addEventListener('keydown', key);
			return () => { document.removeEventListener('keydown', key); document.body.classList.remove('obc-print-ex'); };
		}, []);
		const doPrint = () => printPage({ club: ctx.club });
		const ages = exAges(d, item);
		const row = (title, text) => exPlain(text) ? h('section', { className: 'obc-exprint__row' }, h('h2', null, title), h('div', { className: 'obc-wiki', dangerouslySetInnerHTML: { __html: exHtml(text) } })) : null;
		return h('div', { className: 'obc-exprint' },
			h('div', { className: 'obc-exprint__bar' },
				h('strong', { style: { flex: 1 } }, __('Afdrukvoorbeeld', 'online-basketball-coach')),
				h(Btn, { onClick: onClose }, __('Sluiten', 'online-basketball-coach')),
				h(Btn, { kind: 'primary', onClick: doPrint }, __('Afdrukken of PDF opslaan', 'online-basketball-coach'))),
			h('article', { className: 'obc-exprint__sheet' },
				h('header', { className: 'obc-exprint__head' },
					h('div', { className: 'obc-exprint__club' },
						printLogo(ctx.club),
						h('div', null, h('strong', null, ctx.club.name), h('span', null, [__('Oefening', 'online-basketball-coach'), sprintf(__('Spelmoment: %s', 'online-basketball-coach'), exPhaseName(d, item.phase)), ages.length && sprintf(__('Leeftijd: %s', 'online-basketball-coach'), ages.map((c) => c.name).join(', ')), item.intensity && sprintf(__('Intensiteit: %d/10', 'online-basketball-coach'), item.intensity)].filter(Boolean).join(' · ')))),
					h('h1', null, item.title),
					exSkills(d, item).length > 0 && h('div', { className: 'obc-exchips' }, exSkills(d, item).map((s) => skillChip(s)))),
				row(__('Wedstrijdsituatie', 'online-basketball-coach'), item.situation),
				row(__('Doel', 'online-basketball-coach'), item.goal),
				row(__('Opstelling', 'online-basketball-coach'), item.setup),
				row(__('Uitvoering', 'online-basketball-coach'), item.description),
				row(__('Makkelijker', 'online-basketball-coach'), item.easier),
				row(__('Moeilijker', 'online-basketball-coach'), item.harder),
				row(__('Variatie', 'online-basketball-coach'), item.variation),
				row(__('Decision-making accent', 'online-basketball-coach'), item.question),
				row(__('Coachingspunten', 'online-basketball-coach'), item.coaching),
				d.diagrams && item.diagrams.length > 0 && h('section', { className: 'obc-exprint__diagrams' }, h('h2', null, __('Diagrammen', 'online-basketball-coach')), h(DiagramGrid, { list: item.diagrams })),
				item.images.length > 0 && h('section', { className: 'obc-exprint__diagrams' }, h('h2', null, __('Afbeeldingen', 'online-basketball-coach')), h('div', { className: 'obc-eximgs' }, item.images.map((x, i) => h('figure', { key: x.n, className: 'obc-eximg' }, h('img', { src: x.url, alt: sprintf(__('Afbeelding %d', 'online-basketball-coach'), i + 1) })))))));
	}

	/**
	 * Leerlijn of an exercise in the editor: the learning goals (and their skills) it trains, and per age whether it suits
	 * and in which phase. Without changes the plugin's proposal stays (from the linked skills and age groups).
	 */
	/**
	 * Leerlijn of an exercise in the editor: the learning goals (and their skills) it trains, and per age whether it suits
	 * and in which phase. Without changes the plugin's proposal stays (from the linked skills and age groups).
	 */
	function LrnClassify({ ctx, value, touched, onChange, skillIds, categoryIds }) {
		const [s] = useLoad(() => api(ctx.base + '/leerlijn'), [ctx.clubId]);
		const [add, setAdd] = useState('');
		const auto = value === 'auto' || !value || (!touched && value.mode !== 'manual');
		// Automatic: the proposal for the skills and ages chosen right now, the same rule as on save.
		const [sug, setSug] = useState(null);
		const want = JSON.stringify([skillIds || [], categoryIds || []]);
		useEffect(() => {
			if (!auto) return undefined;
			let live = true;
			const t = setTimeout(() => api(ctx.base + '/leerlijn/suggest', { method: 'POST', data: { skill_ids: skillIds || [], category_ids: categoryIds || [] } }).then((r) => { if (live) setSug(r); }, () => { if (live) setSug({ skills: [], ages: {} }); }), 250);
			return () => { live = false; clearTimeout(t); };
		}, [auto, want, ctx.clubId]);
		if (!s.data) return null;
		const L = s.data; const ix = lrnIndex(L);
		const v = auto ? (sug || (value && value !== 'auto' ? value : { skills: [], ages: {} })) : value && value !== 'auto' ? value : { skills: [], ages: {} };
		const skills = (v.skills || []).filter((c) => ix.skill[c]);
		const ages = Object.assign({}, v.ages || {});
		const emit = (sk) => onChange({ skills: sk, mode: 'manual' });
		const goals = Array.from(new Set(skills.map((c) => ix.skill[c].goal))).map((g) => ix.goal[g]).filter(Boolean);
		const toggleSkill = (c) => emit(skills.indexOf(c) >= 0 ? skills.filter((x) => x !== c) : skills.concat([c]), ages);
		const addGoal = (code) => { if (!code) return; const act = L.skills.filter((x) => x.goal === code).map((x) => x.code); emit(Array.from(new Set(skills.concat(act))), ages); setAdd(''); };
		return h('section', { style: { display: 'flex', flexDirection: 'column', gap: '8px' } },
			h('h3', { className: 'obc-dialog__label' }, __('Leerlijn', 'online-basketball-coach')),
			h('span', { className: 'obc-muted obc-small' }, CFG.bankOff && !skills.length ? __('Kies het leerdoel dat deze oefening traint en de vaardigheden ervan.', 'online-basketball-coach') : auto ? (skills.length ? __('Automatisch voorstel op basis van de gekoppelde vaardigheden en leeftijden. Het verandert mee als je die aanpast; pas het zelf aan om het vast te zetten.', 'online-basketball-coach') : (skillIds || []).length ? __('Automatisch voorstel: de gekoppelde vaardigheden horen bij geen leerdoel. Kies zelf een leerdoel.', 'online-basketball-coach') : __('Automatisch voorstel: koppel eerst vaardigheden, dan stelt de app de leerdoelen en fases per leeftijd voor.', 'online-basketball-coach')) : __('Zelf gekozen: deze vaardigheden blijven staan, ook als de leeftijden veranderen.', 'online-basketball-coach')),
			goals.length ? h('div', { style: { display: 'flex', flexDirection: 'column', gap: '8px' } }, goals.map((g) => h('div', { key: g.code, className: 'obc-lrn-cls' },
				h('div', { style: { display: 'flex', gap: '8px', alignItems: 'baseline' } }, h('strong', { style: { flex: 1, fontSize: '14px' } }, g.name), h('span', { className: 'obc-muted obc-small' }, (L.themes.find((t) => t.code === g.theme) || {}).name),
					h('button', { type: 'button', className: 'obc-iconbtn', 'aria-label': sprintf(__('%s weghalen', 'online-basketball-coach'), g.name), onClick: () => emit(skills.filter((c) => ix.skill[c].goal !== g.code), ages) }, '×')),
				h('div', { style: { display: 'flex', flexWrap: 'wrap', gap: '6px', alignItems: 'center' } },
					L.skills.filter((x) => x.goal === g.code && skills.indexOf(x.code) >= 0).map((x) => h('button', { key: x.code, type: 'button', className: 'obc-exage is-on', 'aria-label': sprintf(__('%s weghalen', 'online-basketball-coach'), x.name), title: __('Weghalen', 'online-basketball-coach'), onClick: () => toggleSkill(x.code) }, x.name + ' ×')),
					(() => { const rest = L.skills.filter((x) => x.goal === g.code && skills.indexOf(x.code) < 0); return rest.length > 0 && h('select', { className: 'obc-input', value: '', onChange: (e) => e.target.value && toggleSkill(e.target.value), 'aria-label': sprintf(__('Vaardigheid toevoegen aan %s', 'online-basketball-coach'), g.name), style: { width: 'auto', maxWidth: '100%' } }, h('option', { value: '' }, plural(rest.length, __('+ %d andere vaardigheid', 'online-basketball-coach'), __('+ %d andere vaardigheden', 'online-basketball-coach'))), rest.map((x) => h('option', { key: x.code, value: x.code }, x.name))); })()))))
				: h('span', { className: 'obc-muted obc-small' }, __('Nog geen leerdoel.', 'online-basketball-coach')),
			h('select', { className: 'obc-input', value: add, onChange: (e) => addGoal(e.target.value), 'aria-label': __('Leerdoel toevoegen', 'online-basketball-coach') },
				h('option', { value: '' }, __('+ Leerdoel', 'online-basketball-coach')),
				L.themes.map((t) => h('optgroup', { key: t.code, label: t.name }, L.goals.filter((g) => g.theme === t.code && goals.indexOf(g) < 0).map((g) => h('option', { key: g.code, value: g.code }, g.name))))),
			h(SearchPick, { items: L.skills.map((x) => ({ id: x.code, title: x.name, meta: (ix.goal[x.goal] || {}).name || '', text: [(ix.goal[x.goal] || {}).name, x.code].join(' ') })), exclude: skills, label: __('Vaardigheid uit de leerlijn zoeken', 'online-basketball-coach'), placeholder: __('+ Vaardigheid zoeken', 'online-basketball-coach'), onPick: (x) => toggleSkill(x.id) }),
			h('span', { className: 'obc-muted obc-small' }, __('De fase (aanleren, toepassen, verbeteren) per leeftijd komt vanzelf uit de leerlijn.', 'online-basketball-coach')),
			!auto && h('div', null, h(Btn, { size: 'sm', kind: 'ghost', onClick: () => onChange('auto') }, __('Automatisch voorstel gebruiken', 'online-basketball-coach'))));
	}

	/** Add or edit an exercise. Diagrams are kept with the form and saved with the exercise. */
	/** from: an exercise to copy; the copy is new and the user's own, the original stays as it is. */
	function ExerciseEditor({ ctx, d, item, from, onClose, onSaved }) {
		const src = item || from;
		const [f, bind, setF] = useForm(src
			? { title: item ? item.title : sprintf(__('%s (kopie)', 'online-basketball-coach'), from.title), tags: (src.tags || []).join(', '), phase: src.phase, goal: src.goal, situation: src.situation || '', setup: src.setup || '', description: src.description, easier: src.easier || '', harder: src.harder || '', variation: src.variation, question: src.question, coaching: src.coaching || '', effect: src.effect, min_players: src.min_players || '', intensity: src.intensity || 5, card: { minutes: (src.card || {}).minutes || '', material: (src.card || {}).material || '' }, skill_ids: src.skill_ids, category_ids: src.category_ids, videos: src.videos.map((v) => v.url), diagrams: src.diagrams, shared: item ? item.shared : false }
			: { title: '', tags: '', phase: 'attack', goal: '', situation: '', setup: '', description: '', easier: '', harder: '', variation: '', question: '', coaching: '', effect: '', min_players: '', intensity: 5, card: { minutes: '', material: '' }, skill_ids: [], category_ids: [], videos: [], diagrams: [], shared: false });
		const ownsIt = !item || item.mine;
		const [q, setQ] = useState('');
		const [url, setUrl] = useState('');
		const [draw, setDraw] = useState(null);
		const [part, setPart] = useState('1');
		const [keep, setKeep] = useState(src ? src.images.map((x) => x.n) : []);
		const [pend, setPend] = useState([]);
		const imgRef = useRef(null);
		const pickImages = () => {
			const files = imgRef.current ? Array.from(imgRef.current.files || []) : [];
			files.reduce((p, file) => p.then(() => imageForm(file).then(([fd, fl]) => setPend((l) => l.concat([{ fd, url: URL.createObjectURL(fl) }])))), Promise.resolve()).then(() => { if (imgRef.current) imgRef.current.value = ''; });
		};
		// Save the exercise, then upload new images one by one (they need the exercise's id).
		const [submit, busy, error] = useSubmit(() => api(ctx.base + '/exercises' + (item ? '/' + item.id : ''), { method: item ? 'PATCH' : 'POST', data: Object.assign({}, f, src ? { keep_images: keep } : {}, from ? { copy_of: from.id } : {}, d.diagrams ? {} : { diagrams: undefined }) })
			.then((r) => pend.reduce((p, x) => p.then(() => docReq(ctx, '/exercises/' + r.item_id + '/media', 'POST', x.fd)), Promise.resolve(r))), (r) => onSaved(r, r.item_id));
		const shownImages = (src ? src.images.filter((x) => keep.indexOf(x.n) >= 0).map((x) => ({ url: x.url, drop: () => setKeep(keep.filter((n) => n !== x.n)) })) : [])
			.concat(pend.map((x, i) => ({ url: x.url, isNew: true, drop: () => setPend(pend.filter((_, j) => j !== i)) })));
		const [delErr, setDelErr] = useState(null);
		const set = (k, v) => setF(Object.assign({}, f, { [k]: v }));
		const toggle = (k, id) => set(k, f[k].indexOf(id) >= 0 ? f[k].filter((x) => x !== id) : f[k].concat([id]));
		const addUrl = () => { const u = url.trim(); if (!u) return; if (!/^https:\/\/\S+\.\S+/i.test(u)) { window.alert(__('Vul een volledige link in, beginnend met https://.', 'online-basketball-coach')); return; } if (f.videos.indexOf(u) < 0) set('videos', f.videos.concat([u])); setUrl(''); };
		const term = q.trim().toLowerCase();
		const types = [];
		d.skills.forEach((s) => { const k = s.type ? s.type.id : 0; let g = types.find((t) => t.k === k); if (!g) { g = { k, name: s.type ? s.type.name : __('Zonder categorie', 'online-basketball-coach'), color: s.type ? s.type.color : 'var(--obc-line-2)', items: [] }; types.push(g); } if (!term || s.title.toLowerCase().indexOf(term) >= 0) g.items.push(s); });
		if (draw) return h(DiagramEditor, { ctx, recognize: d.ai ? (src) => dgRecognize(ctx, src) : null, value: draw.idx === 'new' ? dgFollow(f.diagrams[f.diagrams.length - 1]) : f.diagrams[draw.idx], onCancel: () => setDraw(null), onSave: (val) => { set('diagrams', draw.idx === 'new' ? f.diagrams.concat([val]) : f.diagrams.map((x, i) => (i === draw.idx ? val : x))); setDraw(null); } });
		const del = () => { if (!window.confirm(sprintf(__('Oefening "%s" verwijderen?', 'online-basketball-coach'), item.title))) return; api(ctx.base + '/exercises/' + item.id, { method: 'DELETE' }).then((r) => onSaved(r, null), setDelErr); };
		return h(Dialog, {
			title: item ? __('Oefening bewerken', 'online-basketball-coach') : from ? __('Oefening kopiëren', 'online-basketball-coach') : __('Nieuwe oefening', 'online-basketball-coach'), eyebrow: h('span', { className: 'obc-muted obc-small' }, __('Sjabloon uit het opleidingsplan', 'online-basketball-coach')), onClose,
			foot: h(Fragment, null,
				item && h(Btn, { kind: 'danger', disabled: busy, onClick: del }, __('Verwijderen', 'online-basketball-coach')),
				h('span', { style: { flex: 1 } }),
				h(Btn, { kind: 'ghost', onClick: onClose }, __('Annuleren', 'online-basketball-coach')),
				h(Btn, { kind: 'primary', disabled: busy || !f.title.trim(), onClick: submit }, busy ? __('Bezig…', 'online-basketball-coach') : item ? __('Opslaan', 'online-basketball-coach') : __('Toevoegen', 'online-basketball-coach'))),
		},
			h('div', { style: { padding: '0 26px' } }, h(ErrorNote, { error: error || delErr, onClose: () => setDelErr(null) })),
			h('div', { className: 'obc-dialog__body obc-dialog__body--single obc-exedit' },
				// Four parts as tabs: one part at a time, saved together.
				h('div', { className: 'obc-exedit__tabs' }, h(Tabs, { tabs: [['1', '1 · ' + __('Naam', 'online-basketball-coach')], ['2', '2 · ' + __('Uitvoering', 'online-basketball-coach')], ['3', '3 · ' + __('Kenmerken', 'online-basketball-coach')], ['4', '4 · ' + (d.diagrams ? __('Diagrammen', 'online-basketball-coach') : __('Media', 'online-basketball-coach'))]], value: part, onChange: setPart })),
				part === '1' && h('section', { className: 'obc-exedit__sec', 'aria-label': __('Naam', 'online-basketball-coach') },
					h('header', { className: 'obc-exedit__head' }, h('span', { className: 'obc-exedit__num', 'aria-hidden': 'true' }, '1'), h('div', null, h('h2', { className: 'obc-exedit__title' }, __('Naam', 'online-basketball-coach')), h('span', { className: 'obc-muted obc-small' }, __('Hoe heet de oefening en wat leert de speler?', 'online-basketball-coach')))),
					h(Field, { label: __('Naam', 'online-basketball-coach') }, h('input', Object.assign({ className: 'obc-input', maxLength: 160, required: true, autoFocus: !item }, bind('title')))),
					h(RichField, { label: __('Wedstrijdsituatie (optioneel)', 'online-basketball-coach'), value: f.situation, onChange: (v) => setF((o) => Object.assign({}, o, { situation: v })), placeholder: __('Welk probleem uit de wedstrijd leert de speler oplossen?', 'online-basketball-coach') }),
					h(RichField, { label: __('Doel', 'online-basketball-coach'), value: f.goal, onChange: (v) => setF((o) => Object.assign({}, o, { goal: v })), placeholder: __('Wat moet de speler leren?', 'online-basketball-coach') }),
					h('div', null, h(Btn, { onClick: () => setPart('2') }, __('Verder: Uitvoering →', 'online-basketball-coach')))),
				part === '2' && h('section', { className: 'obc-exedit__sec', 'aria-label': __('Uitvoering', 'online-basketball-coach') },
					h('header', { className: 'obc-exedit__head' }, h('span', { className: 'obc-exedit__num', 'aria-hidden': 'true' }, '2'), h('div', null, h('h2', { className: 'obc-exedit__title' }, __('Uitvoering', 'online-basketball-coach')), h('span', { className: 'obc-muted obc-small' }, __('Hoe de oefening gaat, hoe je hem varieert en waar je op coacht.', 'online-basketball-coach')))),
					h(RichField, { label: __('Opstelling', 'online-basketball-coach'), value: f.setup, onChange: (v) => setF((o) => Object.assign({}, o, { setup: v })), placeholder: __('Veld, rijen of groepen, materiaal; en met meer spelers?', 'online-basketball-coach') }),
					h(RichField, { label: __('Uitvoering', 'online-basketball-coach'), value: f.description, onChange: (v) => setF((o) => Object.assign({}, o, { description: v })), placeholder: __('Het verloop. Werkt de oefening in stappen, begin dan elke alinea vet met de stap (bijv. Aanleren:).', 'online-basketball-coach') }),
					h('div', { className: 'obc-exedit__vars' },
						h(RichField, { label: __('Makkelijker', 'online-basketball-coach'), value: f.easier, onChange: (v) => setF((o) => Object.assign({}, o, { easier: v })), placeholder: __('Hoe maak je het makkelijker?', 'online-basketball-coach') }),
						h(RichField, { label: __('Moeilijker', 'online-basketball-coach'), value: f.harder, onChange: (v) => setF((o) => Object.assign({}, o, { harder: v })), placeholder: __('Hoe maak je het moeilijker?', 'online-basketball-coach') })),
					src && exPlain(src.variation) && h(RichField, { label: __('Variatie', 'online-basketball-coach'), value: f.variation, onChange: (v) => setF((o) => Object.assign({}, o, { variation: v })) }),
					h(RichField, { label: __('Coachingspunten', 'online-basketball-coach'), value: f.coaching, onChange: (v) => setF((o) => Object.assign({}, o, { coaching: v })), placeholder: __('Waar let je als coach op? Eén punt per regel.', 'online-basketball-coach') }),
					h(RichField, { label: __('Decision-making accent', 'online-basketball-coach'), value: f.question, onChange: (v) => setF((o) => Object.assign({}, o, { question: v })), placeholder: __('De keuzes van de speler, één per regel: Als …, dan: …', 'online-basketball-coach') }),
					h('div', null, h(Btn, { onClick: () => setPart('3') }, __('Verder: Kenmerken →', 'online-basketball-coach')))),
				part === '3' && h('section', { className: 'obc-exedit__sec', 'aria-label': __('Kenmerken en koppelingen', 'online-basketball-coach') },
					h('header', { className: 'obc-exedit__head' }, h('span', { className: 'obc-exedit__num', 'aria-hidden': 'true' }, '3'), h('div', null, h('h2', { className: 'obc-exedit__title' }, __('Kenmerken en koppelingen', 'online-basketball-coach')), h('span', { className: 'obc-muted obc-small' }, __('Zo vinden coaches de oefening, en zo hangt hij aan vaardigheden, leeftijden en de leerlijn.', 'online-basketball-coach')))),
					h('datalist', { id: 'obc-ex-tags' }, exAllTags(d).map((t) => h('option', { key: t, value: t }))),
					from && h('span', { className: 'obc-muted obc-small' }, from.author && !from.mine ? sprintf(__('Kopie van "%1$s" van %2$s. Je maakt een eigen oefening; het origineel blijft ongewijzigd.', 'online-basketball-coach'), from.title, from.author) : sprintf(__('Kopie van "%s". Het origineel blijft ongewijzigd.', 'online-basketball-coach'), from.title)),
					h('div', { className: 'obc-exedit__grid' },
						h(Field, { label: __('Tags', 'online-basketball-coach') }, h('input', Object.assign({ className: 'obc-input', maxLength: 1000, placeholder: __('Bijv. pick and roll, warming-up, small sided game', 'online-basketball-coach'), list: 'obc-ex-tags' }, bind('tags'))), h('span', { className: 'obc-muted obc-small' }, __('Scheid tags met een komma. Coaches vinden oefeningen ook via hun tags.', 'online-basketball-coach'))),
						d.is_central ? h('p', { className: 'obc-hint', style: { margin: 0 } }, __('Deze oefening staat in de oefeningenbank: alle coaches zien haar en kunnen haar in hun trainingen gebruiken of kopiëren.', 'online-basketball-coach'))
							: ownsIt && h('div', { style: { display: 'flex', flexDirection: 'column', gap: '4px' } },
								h(Field, { label: __('Delen', 'online-basketball-coach') }, h('select', { className: 'obc-input', value: f.shared ? 'yes' : 'no', onChange: (e) => set('shared', e.target.value === 'yes') }, h('option', { value: 'no' }, __('Niet delen: alleen ik', 'online-basketball-coach')), h('option', { value: 'yes' }, __('Delen met andere coaches', 'online-basketball-coach')))),
								h('span', { className: 'obc-muted obc-small' }, f.shared ? __('Alle coaches zien deze oefening, met jouw naam erbij, en kunnen haar gebruiken of kopiëren. Alleen jij past haar aan.', 'online-basketball-coach') : __('Alleen jij ziet deze oefening (en de beheerder van de site).', 'online-basketball-coach'))),
						h(Field, { label: __('Spelmoment', 'online-basketball-coach') }, h('select', Object.assign({ className: 'obc-input' }, bind('phase')), d.phases.map((p) => h('option', { key: p.key, value: p.key }, p.name)))),
						),
					h('section', { style: { display: 'flex', flexDirection: 'column', gap: '8px' } },
						h('h3', { className: 'obc-dialog__label' }, __('Gekoppelde vaardigheden', 'online-basketball-coach')),
						f.skill_ids.length > 0 && h('div', { className: 'obc-exchips' }, f.skill_ids.map((id) => d.skills.find((s) => s.id === id)).filter(Boolean).map((s) => skillChip(s, () => toggle('skill_ids', s.id)))),
						d.skills.length ? h(Fragment, null,
							h('input', { className: 'obc-input', type: 'search', value: q, placeholder: __('Lijst inperken: typ een deel van de naam', 'online-basketball-coach'), 'aria-label': __('Vaardigheden zoeken', 'online-basketball-coach'), onChange: (e) => setQ(e.target.value) }),
							h('select', { className: 'obc-input', value: '', onChange: (e) => { const id = +e.target.value; if (id) toggle('skill_ids', id); }, 'aria-label': __('Vaardigheid toevoegen', 'online-basketball-coach') },
								h('option', { value: '' }, term ? sprintf(__('+ Vaardigheid toevoegen (%d gevonden)', 'online-basketball-coach'), types.reduce((n, g) => n + g.items.filter((x) => f.skill_ids.indexOf(x.id) < 0).length, 0)) : __('+ Vaardigheid toevoegen', 'online-basketball-coach')),
								types.filter((g) => g.items.some((x) => f.skill_ids.indexOf(x.id) < 0)).map((g) => h('optgroup', { key: g.k, label: g.name }, g.items.filter((x) => f.skill_ids.indexOf(x.id) < 0).map((x) => h('option', { key: x.id, value: x.id }, x.title))))),
							h('span', { className: 'obc-muted obc-small' }, __('De koppeling geldt twee kanten op: de oefening staat ook bij de vaardigheid.', 'online-basketball-coach')))
							: h('span', { className: 'obc-muted obc-small' }, __('De vaardighedenbibliotheek is nog leeg. Voeg vaardigheden toe onder Opleidingsplan.', 'online-basketball-coach'))),
					h('section', { style: { display: 'flex', flexDirection: 'column', gap: '8px' } },
						h('h3', { className: 'obc-dialog__label' }, __('Leeftijdscategorie', 'online-basketball-coach')),
						d.categories.length ? h('div', { className: 'obc-exchips' }, d.categories.map((c) => h('button', { key: c.id, type: 'button', className: cx('obc-exage', f.category_ids.indexOf(c.id) >= 0 && 'is-on'), 'aria-pressed': f.category_ids.indexOf(c.id) >= 0, onClick: () => toggle('category_ids', c.id) }, c.name)))
							: h('span', { className: 'obc-muted obc-small' }, __('Nog geen leeftijdscategorieën. Voeg ze toe onder Instellingen.', 'online-basketball-coach'))),
					CFG.leerlijn && h(LrnClassify, { ctx, value: f.lrn !== undefined ? f.lrn : (item || from ? (item || from).lrn : null), touched: f.lrn !== undefined, onChange: (v) => set('lrn', v), skillIds: f.skill_ids, categoryIds: f.category_ids }),
					h('div', null, h(Btn, { onClick: () => setPart('4') }, d.diagrams ? __('Verder: Diagrammen →', 'online-basketball-coach') : __('Verder: Media →', 'online-basketball-coach')))),
				part === '4' && h('section', { className: 'obc-exedit__sec', 'aria-label': d.diagrams ? __('Diagrammen', 'online-basketball-coach') : __('Afbeeldingen en video’s', 'online-basketball-coach') },
					h('header', { className: 'obc-exedit__head' }, h('span', { className: 'obc-exedit__num', 'aria-hidden': 'true' }, '4'), h('div', null, h('h2', { className: 'obc-exedit__title' }, d.diagrams ? __('Diagrammen', 'online-basketball-coach') : __('Afbeeldingen en video’s', 'online-basketball-coach')), h('span', { className: 'obc-muted obc-small' }, d.diagrams ? __('Teken de opstelling en het verloop. Afbeeldingen en video’s kunnen er ook bij.', 'online-basketball-coach') : __('Bijvoorbeeld een foto van de opstelling of een filmpje van de oefening.', 'online-basketball-coach')))),
					d.diagrams && h('section', { style: { display: 'flex', flexDirection: 'column', gap: '10px' } },
						optional(__('Diagrammen', 'online-basketball-coach')),
						f.diagrams.length > 0 && h(DiagramGrid, { list: f.diagrams, onEdit: (i) => setDraw({ idx: i }), onRemove: (i) => set('diagrams', f.diagrams.filter((_, j) => j !== i)) }),
						h('div', null, h(Btn, { onClick: () => setDraw({ idx: 'new' }) }, __('+ Diagram tekenen', 'online-basketball-coach'))),
						h('span', { className: 'obc-muted obc-small' }, __('Een nieuw diagram begint met de inhoud van het vorige, zodat je de volgende stap van de oefening tekent. Met Alles wissen begin je leeg. Diagrammen worden opgeslagen met de oefening.', 'online-basketball-coach'))),
					h('section', { style: { display: 'flex', flexDirection: 'column', gap: '8px' } },
						optional(__('Afbeeldingen', 'online-basketball-coach')),
						shownImages.length > 0 && h('div', { className: 'obc-eximgs' }, shownImages.map((x, i) => h('figure', { key: x.url, className: 'obc-eximg' },
							h('img', { src: x.url, alt: sprintf(__('Afbeelding %d', 'online-basketball-coach'), i + 1) }),
							h('figcaption', null, x.isNew && h('span', { className: 'obc-muted obc-small', style: { flex: 1 } }, __('Nieuw', 'online-basketball-coach')), h('span', { style: { flex: x.isNew ? 'none' : 1 } }), h('button', { type: 'button', className: 'obc-linkbtn', style: { color: 'var(--obc-muted)' }, onClick: () => window.confirm(__('Deze afbeelding verwijderen?', 'online-basketball-coach')) && x.drop() }, __('Verwijderen', 'online-basketball-coach')))))),
						h('label', { className: 'obc-field' }, h('span', { className: 'obc-muted obc-small' }, __('Png of jpg, bijvoorbeeld een foto van de opstelling.', 'online-basketball-coach')), h('input', { type: 'file', ref: imgRef, accept: '.png,.jpg,.jpeg', multiple: true, disabled: busy, onChange: pickImages })),
						pend.length > 0 && h('span', { className: 'obc-muted obc-small' }, __('Nieuwe afbeeldingen worden geüpload bij Opslaan.', 'online-basketball-coach'))),
					h('section', { style: { display: 'flex', flexDirection: 'column', gap: '8px' } },
						optional(__('Video’s', 'online-basketball-coach')),
						f.videos.map((u) => h('div', { key: u, className: 'obc-inline', style: { minWidth: 0 } }, h('span', { className: 'obc-small', style: { flex: 1, minWidth: 0, overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' } }, '▶ ' + (hostOf(u) || u)), h(Btn, { size: 'sm', kind: 'ghost', onClick: () => set('videos', f.videos.filter((x) => x !== u)) }, __('Verwijderen', 'online-basketball-coach')))),
						h('span', { style: { display: 'flex', gap: '6px' } },
							h('input', { className: 'obc-input', type: 'url', value: url, placeholder: 'https://www.youtube.com/…', 'aria-label': __('Videolink', 'online-basketball-coach'), onChange: (e) => setUrl(e.target.value), onKeyDown: (e) => { if (e.key === 'Enter') { e.preventDefault(); addUrl(); } }, style: { flex: 1, minWidth: 0 } }),
							h(Btn, { disabled: !url.trim(), onClick: addUrl }, __('Toevoegen', 'online-basketball-coach')))))));
	}

	const EX_SOURCE = { own: __('Mijn oefeningen', 'online-basketball-coach'), central: __('Oefeningenbank', 'online-basketball-coach'), shared: __('Gedeeld door coaches', 'online-basketball-coach'), coach: __('Van coaches, niet gedeeld', 'online-basketball-coach') };
	const srcBadge = (r, d) => {
		if (r.source === 'own') return r.shared && !d.is_central ? h('span', null, h(Badge, { tone: 'ok' }, __('Gedeeld', 'online-basketball-coach'))) : null;
		if (r.source === 'central') return d.is_central ? null : h('span', null, h(Badge, { tone: 'accent' }, __('Oefeningenbank', 'online-basketball-coach')));
		return h('span', null, h(Badge, { tone: r.source === 'shared' ? 'info' : 'neutral' }, (r.source === 'shared' ? __('Gedeeld door %s', 'online-basketball-coach') : __('Van %s, niet gedeeld', 'online-basketball-coach')).replace('%s', r.author || __('een coach', 'online-basketball-coach'))));
	};

	/* ---------- central bank: the startpakket exercises for leerlijn 4 (site administrator) ---------- */

	function StartpakketImport({ ctx, onClose }) {
		const [s, reload] = useLoad(() => api(ctx.base + '/exercises/startpakket'), [ctx.clubId]);
		const [run, setRun] = useState(null);
		if (s.error) return h(ErrorNote, { error: s.error });
		if (!s.data) return h(Loading);
		const d = s.data;
		const start = () => {
			const st = { n: 0, total: d.total, added: 0, existed: 0, errors: [], done: false };
			setRun(Object.assign({}, st));
			const step = (offset) => api(ctx.base + '/exercises/startpakket', { method: 'POST', data: { offset } }).then((r) => {
				st.n = r.offset; st.added += r.added; st.existed += r.existed; st.errors = st.errors.concat(r.errors);
				setRun(Object.assign({}, st));
				return r.offset < r.total ? step(r.offset) : null;
			});
			step(0).then(() => null, (e) => { st.errors.push((e && e.message) || __('mislukt', 'online-basketball-coach')); }).then(() => { st.done = true; setRun(Object.assign({}, st)); reload(); });
		};
		// Testing only (goes out again later): take the startpakket exercises out of the bank, so they can be added again.
		const wipe = () => {
			if (!window.confirm(__('Alle oefeningen uit de oefeningenbank verwijderen, ook de oefeningen die niet uit het startpakket komen? Ze verdwijnen ook uit de trainingen waarin ze staan. Daarna kun je het startpakket opnieuw toevoegen.', 'online-basketball-coach'))) return;
			const st = { wipe: true, n: 0, done: false, errors: [] };
			setRun(Object.assign({}, st));
			const step = () => api(ctx.base + '/exercises/startpakket', { method: 'DELETE' }).then((r) => {
				st.n += r.deleted; setRun(Object.assign({}, st));
				return r.left > 0 && r.deleted > 0 ? step() : null;
			});
			step().then(() => null, (e) => { st.errors.push((e && e.message) || __('mislukt', 'online-basketball-coach')); }).then(() => { st.done = true; setRun(Object.assign({}, st)); reload(); });
		};
		const back = h('div', null, h(Btn, { size: 'sm', kind: 'ghost', disabled: run && !run.done, onClick: onClose }, '← ' + __('Terug naar de oefeningenbank', 'online-basketball-coach')));
		return h('div', { className: 'obc-stack' }, back,
			h(Card, { title: __('Startpakket-oefeningen voor de leerlijn', 'online-basketball-coach') },
				h('div', { className: 'obc-stack' },
					h('p', { style: { margin: 0 } }, __('Oefeningen die bij leerlijn 4 horen: elke vaardigheid heeft bij elke leeftijd een oefening in de goede fase (aanleren, toepassen, verbeteren). Met opstellings- en verloopdiagram, coachingspunten en Als-dan-regels. Ze komen in de oefeningenbank en zijn dus voor alle coaches zichtbaar.', 'online-basketball-coach')),
					h('div', { style: { display: 'flex', gap: '8px', flexWrap: 'wrap' } },
						h(Badge, { tone: 'info' }, plural(d.total, __('%d oefening in het startpakket', 'online-basketball-coach'), __('%d oefeningen in het startpakket', 'online-basketball-coach'))),
						h(Badge, { tone: d.present ? 'neutral' : 'ok' }, plural(d.present, __('%d staat al in de bank', 'online-basketball-coach'), __('%d staan al in de bank', 'online-basketball-coach'))),
						d.bank > d.present && h(Badge, { tone: 'neutral' }, plural(d.bank, __('%d oefening in de bank', 'online-basketball-coach'), __('%d oefeningen in de bank', 'online-basketball-coach')))),
					run && !run.wipe && h('progress', { max: run.total || 1, value: run.n, style: { width: '100%' } }),
					run && !run.wipe && h('p', { style: { margin: 0 } }, sprintf(__('%1$d van %2$d verwerkt: %3$d toegevoegd, %4$d stonden er al.', 'online-basketball-coach'), run.n, run.total, run.added, run.existed)),
					run && run.wipe && h('p', { style: { margin: 0 } }, plural(run.n, __('%d oefening verwijderd.', 'online-basketball-coach'), __('%d oefeningen verwijderd.', 'online-basketball-coach')) + (run.done ? '' : ' …')),
					run && !run.done && h('p', { className: 'obc-hint', style: { margin: 0 } }, __('Laat dit scherm open tot het klaar is. Stop je eerder, dan start je later gewoon opnieuw: wat al in de bank staat, wordt overgeslagen.', 'online-basketball-coach')),
					run && run.errors.length > 0 && h(Alert, { tone: 'error' }, h('strong', null, __('Niet toegevoegd', 'online-basketball-coach')), h('ul', { style: { margin: '6px 0 0', paddingLeft: '20px' } }, run.errors.slice(0, 50).map((e, i) => h('li', { key: i }, e)))),
					h('div', { className: 'obc-form__actions' },
						run && run.done && !run.wipe ? h(Btn, { kind: 'primary', onClick: onClose }, __('Naar de oefeningenbank', 'online-basketball-coach'))
							: h(Btn, { kind: 'primary', disabled: (run && !run.done) || d.present >= d.total, onClick: start }, d.present ? __('Ontbrekende oefeningen toevoegen', 'online-basketball-coach') : __('Oefeningen toevoegen', 'online-basketball-coach')),
						d.bank > 0 && h(Btn, { kind: 'danger', disabled: run && !run.done, onClick: wipe }, __('Oefeningen resetten', 'online-basketball-coach'))))));
	}

	/* ---------- central bank: exercises of onlinebasketballcoach.nl (site administrator) ---------- */

	function ObcExerciseImport({ ctx, onClose }) {
		const [s, reload] = useLoad(() => api(ctx.base + '/exercises/import-obc'), [ctx.clubId]);
		const [picked, setPicked] = useState(null);
		const [q, setQ] = useState('');
		const [phase, setPhase] = useState('');
		const [onlyNew, setOnlyNew] = useState(true);
		const [limit, setLimit] = useState(100);
		const [run, setRun] = useState(null);
		if (s.error) return h(ErrorNote, { error: s.error });
		if (!s.data) return h(Loading);
		const d = s.data;
		const fresh = d.items.filter((x) => !x.exists).map((x) => x.src);
		const sel = picked || fresh;
		const phases = Array.from(new Set(d.items.map((x) => x.phase)));
		const ql = q.trim().toLowerCase();
		const rows = d.items.filter((x) => (!onlyNew || !x.exists) && (!phase || x.phase === phase) && (!ql || (x.title + ' ' + x.goal + ' ' + x.tags.join(' ') + ' ' + x.skills.join(' ')).toLowerCase().indexOf(ql) >= 0));
		const shown = rows.slice(0, limit);
		const vis = rows.filter((x) => !x.exists).map((x) => x.src);
		const allOn = vis.length > 0 && vis.every((t) => sel.indexOf(t) >= 0);
		const toggle = (t) => setPicked(sel.indexOf(t) >= 0 ? sel.filter((x) => x !== t) : sel.concat([t]));
		const toggleAll = () => setPicked(allOn ? sel.filter((t) => vis.indexOf(t) < 0) : sel.concat(vis.filter((t) => sel.indexOf(t) < 0)));
		const title = (src) => (d.items.find((x) => x.src === src) || {}).title || ('#' + src);
		const start = () => {
			const todo = sel.slice(); const parts = [];
			for (let i = 0; i < todo.length; i += d.batch) parts.push(todo.slice(i, i + d.batch));
			const st = { n: 0, total: todo.length, ok: 0, skipped: 0, errors: [], warnings: [], done: false };
			setRun(Object.assign({}, st));
			parts.reduce((p, part) => p.then(() => api(ctx.base + '/exercises/import-obc', { method: 'POST', data: { srcs: part } }).then((r) => {
				r.results.forEach((x) => {
					if (x.status === 'ok') st.ok++; else if (x.status === 'skipped') st.skipped++; else st.errors.push(title(x.src) + ': ' + x.message);
					(x.warnings || []).forEach((w) => st.warnings.push(title(x.src) + ': ' + w));
				});
			}, (e) => { part.forEach((x) => st.errors.push(title(x) + ': ' + ((e && e.message) || __('mislukt', 'online-basketball-coach')))); }).then(() => { st.n += part.length; setRun(Object.assign({}, st)); })), Promise.resolve())
				.then(() => { st.done = true; setRun(Object.assign({}, st)); setPicked(null); reload(); });
		};
		const meta = (x) => [x.diagrams && plural(x.diagrams, __('%d diagram', 'online-basketball-coach'), __('%d diagrammen', 'online-basketball-coach')), x.images && plural(x.images, __('%d afbeelding', 'online-basketball-coach'), __('%d afbeeldingen', 'online-basketball-coach')), x.videos && plural(x.videos, __('%d video', 'online-basketball-coach'), __('%d video’s', 'online-basketball-coach')), x.min_players && sprintf(__('vanaf %d spelers', 'online-basketball-coach'), x.min_players), x.intensity && sprintf(__('intensiteit %d', 'online-basketball-coach'), x.intensity)].filter(Boolean).join(' · ');
		const back = h('div', null, h(Btn, { size: 'sm', kind: 'ghost', disabled: run && !run.done, onClick: onClose }, '← ' + __('Terug naar de oefeningenbank', 'online-basketball-coach')));
		if (run) {
			return h('div', { className: 'obc-stack' }, back,
				h(Card, { title: run.done ? __('Import klaar', 'online-basketball-coach') : __('Bezig met importeren…', 'online-basketball-coach') },
					h('div', { className: 'obc-stack' },
						h('progress', { max: run.total || 1, value: run.n, style: { width: '100%' } }),
						h('p', { style: { margin: 0 } }, sprintf(__('%1$d van %2$d verwerkt: %3$d geïmporteerd, %4$d stonden er al, %5$d mislukt.', 'online-basketball-coach'), run.n, run.total, run.ok, run.skipped, run.errors.length)),
						!run.done && h('p', { className: 'obc-hint', style: { margin: 0 } }, __('Laat dit scherm open tot de import klaar is. Stop je eerder, dan start je later gewoon opnieuw: wat al binnen is, wordt overgeslagen.', 'online-basketball-coach')),
						run.errors.length > 0 && h(Alert, { tone: 'error' }, h('strong', null, __('Niet geïmporteerd', 'online-basketball-coach')), h('ul', { style: { margin: '6px 0 0', paddingLeft: '20px' } }, run.errors.slice(0, 50).map((e, i) => h('li', { key: i }, e)))),
						run.warnings.length > 0 && h(Alert, { tone: 'info' }, h('strong', null, sprintf(__('Afbeeldingen die niet konden worden opgehaald (%d)', 'online-basketball-coach'), run.warnings.length)), h('ul', { style: { margin: '6px 0 0', paddingLeft: '20px' } }, run.warnings.slice(0, 50).map((e, i) => h('li', { key: i }, e)))),
						run.done && h('div', { className: 'obc-form__actions' }, h(Btn, { kind: 'primary', onClick: onClose }, __('Naar de oefeningenbank', 'online-basketball-coach')), h(Btn, { onClick: () => setRun(null) }, __('Terug naar het overzicht', 'online-basketball-coach'))))));
		}
		return h('div', { className: 'obc-stack' }, back,
			h('div', null, h('h2', { className: 'obc-card__title', style: { margin: '0 0 4px', fontSize: '20px' } }, __('Oefeningen van onlinebasketballcoach.nl', 'online-basketball-coach')),
				h('p', { className: 'obc-hint', style: { margin: 0 } }, __('De oefeningen van de oude site, met doel, organisatie, uitvoering per stap, variatie en progressie. De diagrammen zijn omgezet naar bewerkbare diagrammen; waar dat niet lukte, komt het plaatje mee. Ze komen in de oefeningenbank en zijn dus voor alle coaches zichtbaar.', 'online-basketball-coach'), ' ',
					d.local ? __('Afbeeldingen worden gekopieerd uit de uploads-map van deze site.', 'online-basketball-coach') : __('Afbeeldingen worden gedownload van onlinebasketballcoach.nl; die site moet bereikbaar zijn.', 'online-basketball-coach'))),
			h('div', { style: { display: 'flex', gap: '8px', flexWrap: 'wrap' } },
				h(Badge, { tone: 'ok' }, plural(fresh.length, __('%d nieuw', 'online-basketball-coach'), __('%d nieuw', 'online-basketball-coach'))),
				d.items.length > fresh.length && h(Badge, { tone: 'neutral' }, plural(d.items.length - fresh.length, __('%d al geïmporteerd', 'online-basketball-coach'), __('%d al geïmporteerd', 'online-basketball-coach'))),
				h(Badge, { tone: 'info' }, plural(d.items.filter((x) => x.diagrams).length, __('%d met diagram', 'online-basketball-coach'), __('%d met diagrammen', 'online-basketball-coach'))),
				h(Badge, { tone: 'info' }, plural(d.items.filter((x) => x.skills.length).length, __('%d gekoppeld aan een vaardigheid', 'online-basketball-coach'), __('%d gekoppeld aan een vaardigheid', 'online-basketball-coach')))),
			h('div', { style: { display: 'flex', gap: '10px', flexWrap: 'wrap', alignItems: 'center' } },
				h('input', { className: 'obc-input', type: 'search', value: q, onChange: (e) => { setQ(e.target.value); setLimit(100); }, placeholder: __('Zoek op naam, tag of vaardigheid', 'online-basketball-coach'), 'aria-label': __('Zoeken', 'online-basketball-coach'), style: { maxWidth: '280px' } }),
				h('select', { className: 'obc-input', value: phase, onChange: (e) => { setPhase(e.target.value); setLimit(100); }, 'aria-label': __('Spelmoment', 'online-basketball-coach'), style: { maxWidth: '240px' } }, h('option', { value: '' }, __('Alle spelmomenten', 'online-basketball-coach')), phases.map((t) => h('option', { key: t, value: t }, t))),
				h(Check, { label: __('Alleen nog niet geïmporteerd', 'online-basketball-coach'), checked: onlyNew, onChange: (v) => { setOnlyNew(v); setLimit(100); } }),
				h('span', { className: 'obc-muted obc-small' }, plural(rows.length, __('%d oefening', 'online-basketball-coach'), __('%d oefeningen', 'online-basketball-coach')))),
			h(Card, { pad: false }, h(Table, {
				rowKey: (r) => r.src, rows: shown, empty: __('Geen oefeningen gevonden.', 'online-basketball-coach'),
				columns: [
					{ key: 'pick', label: h('input', { type: 'checkbox', checked: allOn, disabled: !vis.length, onChange: toggleAll, 'aria-label': __('Alle nieuwe oefeningen kiezen', 'online-basketball-coach'), style: { width: '18px', height: '18px', margin: 0 } }), render: (r) => h('input', { type: 'checkbox', checked: !r.exists && sel.indexOf(r.src) >= 0, disabled: r.exists, onChange: () => toggle(r.src), 'aria-label': r.title, style: { width: '18px', height: '18px', margin: 0 } }) },
					{ key: 'title', label: __('Oefening', 'online-basketball-coach'), render: (r) => h('div', { style: { display: 'flex', flexDirection: 'column', gap: '3px', maxWidth: '520px' } },
						h('strong', null, r.title),
						r.goal && h('span', { className: 'obc-small' }, r.goal),
						r.excerpt && h('span', { className: 'obc-small obc-muted' }, r.excerpt),
						r.tags.length > 0 && h('span', { className: 'obc-small obc-muted' }, r.tags.map((t) => '#' + t).join(' ')),
						r.url && h('a', { href: r.url, target: '_blank', rel: 'noopener', className: 'obc-small' }, __('Op de oude site →', 'online-basketball-coach'))) },
					{ key: 'phase', label: __('Spelmoment', 'online-basketball-coach'), render: (r) => h('span', { className: 'obc-small' }, r.phase) },
					{ key: 'skills', label: __('Vaardigheden', 'online-basketball-coach'), render: (r) => h('span', { className: 'obc-small' }, r.skills.join(', ') || '—') },
					{ key: 'meta', label: __('Inhoud', 'online-basketball-coach'), render: (r) => h('span', { className: 'obc-small obc-muted' }, meta(r) || '—') },
					{ key: 'state', label: __('Status', 'online-basketball-coach'), render: (r) => h(Badge, { tone: r.exists ? 'neutral' : 'ok' }, r.exists ? __('Al geïmporteerd', 'online-basketball-coach') : __('Nieuw', 'online-basketball-coach')) },
				],
			})),
			rows.length > shown.length && h('div', null, h(Btn, { onClick: () => setLimit(limit + 200) }, sprintf(__('Meer tonen (%d van %d)', 'online-basketball-coach'), shown.length, rows.length))),
			h('div', { className: 'obc-form__actions', style: { display: 'flex', gap: '10px', alignItems: 'center', flexWrap: 'wrap', position: 'sticky', bottom: 0, background: 'var(--obc-paper)', padding: '12px 0', borderTop: '1px solid var(--obc-line)' } },
				h(Btn, { kind: 'primary', disabled: !sel.length, onClick: start }, sprintf(__('%d oefeningen importeren', 'online-basketball-coach'), sel.length)),
				h(Btn, { onClick: onClose }, __('Annuleren', 'online-basketball-coach'))));
	}

	/** Date an exercise was added (YYYY-MM-DD, site time), and helpers for the "added" filter. */
	const exDay = (x) => String(x.created_at || '').slice(0, 10);
	const exDaysAgo = (n) => { const t = new Date(Date.now() - n * 86400000); return new Date(t.getTime() - t.getTimezoneOffset() * 60000).toISOString().slice(0, 10); };
	const exAddedText = (x) => (exDay(x) ? new Date(exDay(x) + 'T12:00:00').toLocaleDateString(LOCALE, { day: 'numeric', month: 'short', year: 'numeric' }) : '');
	/** The fixed tag of small sided games (games with few players per side); the server adds it on import and in migration v28. */
	const EX_SSG = 'Small sided game';
	const exIsSsg = (x) => (x.tags || []).some((t) => t.toLowerCase() === EX_SSG.toLowerCase());
	/** The exercises of a training (in order, once each), for the exercise cards. */
	const trExIds = (f) => Array.from(new Set([].concat(...((f && f.blocks) || []).map((b) => (b.items || []).map((it) => it.exercise_id))).filter(Boolean)));
	const exSort = (list, how) => (how === 'new' ? list.slice().sort((a, b) => String(b.created_at || '').localeCompare(String(a.created_at || '')) || b.id - a.id) : list);

	function Exercises({ ctx, openId }) {
		const [s, , set] = useLoad(() => api(ctx.base + '/exercises'), [ctx.clubId]);
		const [tab, setTab] = useBackState('Exercises.tab', 'bank');
		const [q, setQ] = useBackState('Exercises.q', '');
		const [phase, setPhase] = useBackState('Exercises.phase', '');
		const [skill, setSkill] = useBackState('Exercises.skill', '');
		const [age, setAge] = useBackState('Exercises.age', '');
		const [open, setOpen] = useState(openId ? { id: openId } : null);
		const [importing, setImporting] = useState(false);
		const [src, setSrc] = useBackState('Exercises.src', '');
		const [obcImp, setObcImp] = useState(false);
		const [startImp, setStartImp] = useState(false);
		const [limit, setLimit] = useState(100);
		const [tag, setTag] = useBackState('Exercises.tag', '');
		const [tagAdmin, setTagAdmin] = useState(false);
		const [xImp, setXImp] = useState(false);
		const [xMsg, setXMsg] = useState(null);
		const [added, setAdded] = useBackState('Exercises.added', '');
		const [addedFrom, setAddedFrom] = useBackState('Exercises.addedFrom', '');
		const [addedTo, setAddedTo] = useBackState('Exercises.addedTo', '');
		const [ssg, setSsg] = useBackState('Exercises.ssg', false);
		const [sort, setSort] = useBackState('Exercises.sort', 'name');
		const [picked, setPicked] = useState({});
		const dFull = useFullExercises(ctx, s.data, open ? [open.id, open.copy] : []);
		const page = (body, actions) => h(Page, { title: ctx.club.kind === 'central' ? __('Oefeningenbank', 'online-basketball-coach') : __('Oefeningen', 'online-basketball-coach'), actions }, body);
		if (s.error) return page(h(ErrorNote, { error: s.error }));
		if (!s.data) return page(h(Loading));
		const d = dFull;
		if (startImp) return page(h(StartpakketImport, { ctx, onClose: () => { setStartImp(false); api(ctx.base + '/exercises').then(set, () => null); } }));
		if (obcImp) return page(h(ObcExerciseImport, { ctx, onClose: () => { setObcImp(false); api(ctx.base + '/exercises').then(set, () => null); } }));
		const term = q.trim().toLowerCase();
		const since = added === 'date' ? addedFrom : added ? exDaysAgo(+added) : '';
		const until = added === 'date' ? addedTo : '';
		const filtered = !!(term || phase || skill || age || src || tag || since || until || ssg);
		const ssgN = d.items.filter(exIsSsg).length;
		const rows = !filtered ? [] : exSort(d.items.filter((x) => (!since || exDay(x) >= since) && (!until || exDay(x) <= until) && (!ssg || exIsSsg(x)) && (!tag || (x.tags || []).indexOf(tag) >= 0) && (!src || x.source === src) && (!term || (x.title + ' ' + exPlain(x.goal) + ' ' + (x.tags || []).join(' ') + ' ' + (x.light ? x.text : exPlain(x.description))).toLowerCase().indexOf(term) >= 0) && (!phase || x.phase === phase) && (!skill || x.skill_ids.indexOf(+skill) >= 0) && (!age || x.category_ids.indexOf(+age) >= 0)), sort === 'new' || since || until ? 'new' : 'name');
		const recent = exSort(d.items, 'new').slice(0, 8);
		const showAdded = sort === 'new' || !!since || !!until;
		const cur = open && open.id ? d.items.find((x) => x.id === open.id) : null;
		const copyOf = open && open.copy ? d.items.find((x) => x.id === open.copy) : null;
		const removeEx = (x) => { if (!window.confirm(sprintf(__('Oefening "%s" van %s verwijderen uit de oefeningenbank?', 'online-basketball-coach'), x.title, x.author || __('een ander', 'online-basketball-coach')))) return; api(ctx.base + '/exercises/' + x.id, { method: 'DELETE' }).then((r) => { set(r); setOpen(null); }, (e) => window.alert((e && e.message) || __('Verwijderen lukte niet.', 'online-basketball-coach'))); };
		const pickedIds = d.items.filter((x) => picked[x.id]).map((x) => x.id);
		const shown = rows.slice(0, limit);
		const pickMany = (list, on) => { const n = Object.assign({}, picked); list.forEach((r) => { if (on) n[r.id] = true; else delete n[r.id]; }); setPicked(n); };
		// Export: the selection if there is one, else what the filter shows, else everything.
		const exportEx = () => {
			const list = (pickedIds.length ? d.items.filter((x) => picked[x.id]) : filtered ? rows : d.items).filter((x) => x.mine || d.site_admin);
			if (!list.length) { setXMsg({ tone: 'info', text: __('Je kunt je eigen oefeningen exporteren. Kies Mijn eigen oefeningen of filter op je eigen oefeningen.', 'online-basketball-coach') }); return; }
			if (list.length > 500) { setXMsg({ tone: 'info', text: sprintf(__('Je kunt %d oefeningen tegelijk exporteren. Gebruik een filter.', 'online-basketball-coach'), 500) }); return; }
			if (!window.confirm(plural(list.length, __('%d oefening exporteren naar een bestand? Het bestand kun je importeren in Online Basketball Coach of TC Portaal.', 'online-basketball-coach'), __('%d oefeningen exporteren naar een bestand? Het bestand kun je importeren in Online Basketball Coach of TC Portaal.', 'online-basketball-coach')))) return;
			exchangeExport(ctx, { exercise_ids: list.map((x) => x.id) }).then(() => setXMsg(null), (e) => setXMsg({ tone: 'error', text: e.message }));
		};
		const bySkill = (id) => { setOpen(null); setTab('bank'); setQ(''); setPhase(''); setAge(''); setTag(''); setSkill(String(id)); };
		const byTag = (t) => { setOpen(null); setTab('bank'); setQ(''); setPhase(''); setAge(''); setSkill(''); setTag(t); setLimit(100); };
		const tags = exAllTags(d);
		const groups = [];
		d.skills.forEach((sk) => { const k = sk.type ? sk.type.id : 0; let g = groups.find((x) => x.k === k); if (!g) { g = { k, name: sk.type ? sk.type.name : __('Zonder categorie', 'online-basketball-coach'), color: sk.type ? sk.type.color : 'var(--obc-line-2)', items: [] }; groups.push(g); } g.items.push(sk); });
		const sel = (value, onChange, label, opts) => h('select', { className: 'obc-input', value, onChange: (e) => onChange(e.target.value), 'aria-label': label, style: { width: 'auto', maxWidth: '260px' } }, h('option', { value: '' }, label), opts);
		return page(h('div', { className: 'obc-stack' },
			h('p', { className: 'obc-hint', style: { margin: 0 } }, d.is_central
				? __('Oefeningen die je hier maakt, ziet elke coach. Je ziet ook alle oefeningen van coaches, gedeeld of niet; met Kopiëren neem je er een op in de oefeningenbank.', 'online-basketball-coach')
				: __('Je eigen oefeningen, de oefeningenbank en wat andere coaches delen. Elke oefening hangt aan vaardigheden uit je bibliotheek. Een oefening van een ander gebruik je direct in een training, of je maakt er met Kopiëren je eigen versie van. Zet een eigen oefening op Delen om haar met alle coaches te delen.', 'online-basketball-coach')),
			xMsg && h(Alert, { tone: xMsg.tone, onClose: () => setXMsg(null) }, xMsg.text),
			xImp && h(ExchangeImport, { ctx, teams: null, onClose: () => setXImp(false), onDone: () => { setXImp(false); api(ctx.base + '/exercises').then(set, () => null); } }),
			h(Tabs, { tabs: [['bank', __('Oefeningenbank', 'online-basketball-coach')], ['skills', __('Per vaardigheid', 'online-basketball-coach')]], value: tab, onChange: setTab }),
			tab === 'bank' ? h(Fragment, null,
				h('div', { className: 'obc-inline', style: { flexWrap: 'wrap', gap: '8px' } },
					h('input', { className: 'obc-input', type: 'search', value: q, placeholder: __('Zoeken', 'online-basketball-coach'), 'aria-label': __('Zoeken', 'online-basketball-coach'), onChange: (e) => setQ(e.target.value), style: { width: '220px' } }),
					ssgN > 0 && h('button', { type: 'button', className: cx('obc-btn obc-btn--secondary obc-exssg', ssg && 'is-on'), 'aria-pressed': ssg ? 'true' : 'false', title: __('Small sided games: spelvormen met weinig spelers per kant, zoals 2-tegen-2, 3-tegen-3 en 4-tegen-4.', 'online-basketball-coach'), onClick: () => setSsg(!ssg) }, (ssg ? '✓ ' : '') + sprintf(__('Alleen spelvormen (%d)', 'online-basketball-coach'), ssgN)),
					sel(phase, setPhase, __('Alle spelmomenten', 'online-basketball-coach'), d.phases.map((p) => h('option', { key: p.key, value: p.key }, p.name))),
					sel(skill, setSkill, __('Alle vaardigheden', 'online-basketball-coach'), d.skills.map((x) => h('option', { key: x.id, value: x.id }, x.title))),
					d.categories.length > 0 && sel(age, setAge, __('Alle leeftijden', 'online-basketball-coach'), d.categories.map((c) => h('option', { key: c.id, value: c.id }, c.name))),
					tags.length > 0 && sel(tag, setTag, __('Alle tags', 'online-basketball-coach'), tags.map((t) => h('option', { key: t, value: t }, t))),
					sel(src, setSrc, __('Alle bronnen', 'online-basketball-coach'), Object.keys(EX_SOURCE).filter((k) => d.items.some((x) => x.source === k)).map((k) => h('option', { key: k, value: k }, EX_SOURCE[k]))),
					sel(added, (v) => { setAdded(v); if (v === 'date' && !addedFrom) setAddedFrom(exDaysAgo(30)); }, __('Toegevoegd: altijd', 'online-basketball-coach'), [['7', __('Toegevoegd: afgelopen week', 'online-basketball-coach')], ['30', __('Toegevoegd: afgelopen maand', 'online-basketball-coach')], ['90', __('Toegevoegd: afgelopen 3 maanden', 'online-basketball-coach')], ['365', __('Toegevoegd: afgelopen jaar', 'online-basketball-coach')], ['date', __('Toegevoegd in periode…', 'online-basketball-coach')]].map(([v, l]) => h('option', { key: v, value: v }, l))),
					added === 'date' && h('label', { className: 'obc-exdate' }, h('span', null, __('van', 'online-basketball-coach')), h('input', { className: 'obc-input', type: 'date', value: addedFrom, max: addedTo || exDaysAgo(0), 'aria-label': __('Toegevoegd vanaf', 'online-basketball-coach'), onChange: (e) => setAddedFrom(e.target.value) })),
					added === 'date' && h('label', { className: 'obc-exdate' }, h('span', null, __('t/m', 'online-basketball-coach')), h('input', { className: 'obc-input', type: 'date', value: addedTo, min: addedFrom || undefined, max: exDaysAgo(0), 'aria-label': __('Toegevoegd tot en met', 'online-basketball-coach'), onChange: (e) => setAddedTo(e.target.value) })),
					filtered && !since && !until && h('select', { className: 'obc-input', value: sort, onChange: (e) => setSort(e.target.value), 'aria-label': __('Sorteren', 'online-basketball-coach'), style: { width: 'auto' } }, h('option', { value: 'name' }, __('Op naam', 'online-basketball-coach')), h('option', { value: 'new' }, __('Nieuwste eerst', 'online-basketball-coach'))),
					filtered && h(Btn, { size: 'sm', kind: 'ghost', onClick: () => { setQ(''); setPhase(''); setSkill(''); setAge(''); setSrc(''); setTag(''); setSsg(false); setAdded(''); setAddedFrom(''); setAddedTo(''); setSort('name'); setLimit(100); } }, __('Filters wissen', 'online-basketball-coach'))),
				pickedIds.length > 0 && h('div', { className: 'obc-exbulk', role: 'status' },
					h('strong', null, plural(pickedIds.length, __('%d oefening geselecteerd', 'online-basketball-coach'), __('%d oefeningen geselecteerd', 'online-basketball-coach'))),
					(() => { const out = pickedIds.filter((id) => !rows.some((r) => r.id === id)).length; return out > 0 && h('span', { className: 'obc-muted obc-small' }, plural(out, __('waarvan %d buiten dit filter', 'online-basketball-coach'), __('waarvan %d buiten dit filter', 'online-basketball-coach'))); })(),
					h('span', { style: { flex: 1 } }),
					h(Btn, { size: 'sm', kind: 'primary', onClick: exportEx }, __('Selectie exporteren', 'online-basketball-coach')),
					h(Btn, { size: 'sm', kind: 'ghost', onClick: () => setPicked({}) }, __('Selectie wissen', 'online-basketball-coach'))),
				!filtered ? h(Card, null, h('div', { className: 'obc-stack', style: { alignItems: 'flex-start' } },
					h('strong', null, sprintf(__('%d oefeningen in de bank', 'online-basketball-coach'), d.items.length)),
					h('p', { className: 'obc-hint', style: { margin: 0 } }, __('Zoek op naam of kies een spelmoment, vaardigheid, leeftijd, tag of bron om oefeningen te zien.', 'online-basketball-coach')),
					h('div', { style: { display: 'flex', gap: '6px', flexWrap: 'wrap' } }, d.phases.filter((p) => d.items.some((x) => x.phase === p.key)).map((p) => h(Btn, { key: p.key, size: 'sm', onClick: () => setPhase(p.key) }, p.name))),
					d.items.some((x) => x.mine) && h(Btn, { size: 'sm', kind: 'ghost', onClick: () => setSrc('own') }, __('Mijn eigen oefeningen', 'online-basketball-coach')),
					recent.length > 0 && h('section', { 'aria-label': __('Laatst toegevoegd', 'online-basketball-coach'), style: { width: '100%', borderTop: '1px solid var(--obc-line)', paddingTop: '14px', marginTop: '4px', display: 'flex', flexDirection: 'column', gap: '8px' } },
						h('div', { style: { display: 'flex', alignItems: 'baseline', gap: '10px', flexWrap: 'wrap' } }, h('strong', { style: { flex: 1 } }, __('Laatst toegevoegd', 'online-basketball-coach')),
							h('button', { type: 'button', className: 'obc-linkbtn obc-small', onClick: () => { setAdded('30'); setLimit(100); } }, __('Alles van de afgelopen maand →', 'online-basketball-coach'))),
						h('ul', { className: 'obc-exrecent' }, recent.map((x) => h('li', { key: x.id },
							h('button', { type: 'button', className: 'obc-linkbtn', style: { fontWeight: 600, textAlign: 'left', color: 'var(--obc-ink)' }, onClick: () => setOpen({ id: x.id }) }, x.title),
							h('span', { className: 'obc-muted obc-small', style: { whiteSpace: 'nowrap' } }, [exAddedText(x), x.author].filter(Boolean).join(' · ')))))))) :
				h(Card, { pad: false }, h(Table, {
					rowKey: (r) => r.id, rows: shown, rowClass: (r) => (picked[r.id] ? 'is-picked' : ''),
					empty: d.items.length ? __('Geen oefeningen met dit filter.', 'online-basketball-coach') : d.can_edit ? __('Nog geen oefeningen. Voeg de eerste toe met + Oefening.', 'online-basketball-coach') : __('Nog geen oefeningen.', 'online-basketball-coach'),
					columns: (d.can_edit ? [{ key: 'pick', label: h('input', { type: 'checkbox', 'aria-label': __('Alles in deze lijst selecteren', 'online-basketball-coach'), checked: shown.length > 0 && shown.every((r) => picked[r.id]), onChange: (e) => pickMany(shown, e.target.checked) }), render: (r) => h('input', { type: 'checkbox', 'aria-label': sprintf(__('%s selecteren', 'online-basketball-coach'), r.title), checked: !!picked[r.id], onChange: (e) => pickMany([r], e.target.checked) }) }] : []).concat([
						{ key: 'title', label: __('Oefening', 'online-basketball-coach'), render: (r) => h('div', { style: { display: 'flex', flexDirection: 'column', gap: '2px', minWidth: '200px' } },
							h('button', { type: 'button', className: 'obc-linkbtn', style: { fontWeight: 700, textAlign: 'left', fontSize: '14px' }, onClick: () => setOpen({ id: r.id }) }, r.title),
							r.goal && h('span', { className: 'obc-muted obc-small' }, exPlain(r.goal)),
							srcBadge(r, d),
							exMeta(r, d.diagrams) && h('span', { className: 'obc-small', style: { color: 'var(--obc-info, #015c8c)', fontWeight: 600 } }, exMeta(r, d.diagrams))) },
						{ key: 'skills', label: __('Vaardigheden', 'online-basketball-coach'), render: (r) => h('div', { className: 'obc-exchips' }, exSkills(d, r).map((x) => skillChip(x, () => setSkill(String(x.id))))) },
						{ key: 'age', label: __('Leeftijd', 'online-basketball-coach'), render: (r) => h('span', { className: 'obc-small' }, exAges(d, r).map((c) => c.code || c.name).join(', ') || '–') },
						{ key: 'phase', label: __('Spelmoment', 'online-basketball-coach'), render: (r) => phasePill(d, r.phase, () => setPhase(r.phase)) },
					]).concat(showAdded ? [{ key: 'added', label: __('Toegevoegd', 'online-basketball-coach'), render: (r) => h('span', { className: 'obc-small', style: { whiteSpace: 'nowrap' } }, exAddedText(r)) }] : []),
				})),
				rows.length > limit && h('div', { style: { display: 'flex', gap: '10px', alignItems: 'center' } }, h(Btn, { onClick: () => setLimit(limit + 200) }, __('Meer tonen', 'online-basketball-coach')), h('span', { className: 'obc-muted obc-small' }, sprintf(__('%1$d van %2$d oefeningen', 'online-basketball-coach'), limit, rows.length))))
				: h(Fragment, null,
					h('p', { className: 'obc-hint', style: { margin: 0 } }, __('Alle vaardigheden uit de bibliotheek met het aantal oefeningen. Zo zie je welke vaardigheden nog geen oefenstof hebben.', 'online-basketball-coach')),
					groups.length ? h('div', { className: 'obc-exgroups' }, groups.map((g) => h(Card, { key: g.k, pad: false, title: h('span', { style: { display: 'inline-flex', alignItems: 'center', gap: '8px' } }, h('span', { className: 'obc-exchip__dot', style: { background: g.color, width: '10px', height: '10px' } }), g.name) },
						h('ul', { className: 'obc-exskills' }, g.items.map((sk) => { const list = d.items.filter((x) => x.skill_ids.indexOf(sk.id) >= 0); return h('li', { key: sk.id },
							h('div', { style: { display: 'flex', justifyContent: 'space-between', gap: '10px', alignItems: 'baseline' } },
								h('button', { type: 'button', className: 'obc-linkbtn', style: { fontWeight: 600, color: 'var(--obc-ink)', fontSize: '14px', textAlign: 'left' }, onClick: () => bySkill(sk.id) }, sk.title),
								h('span', { className: 'obc-muted obc-small', style: { whiteSpace: 'nowrap' } }, plural(list.length, __('%d oefening', 'online-basketball-coach'), __('%d oefeningen', 'online-basketball-coach')))),
							!list.length && h(Badge, { tone: 'warn' }, __('Nog geen oefening', 'online-basketball-coach')),
							list.length > 0 && h('button', { type: 'button', className: 'obc-linkbtn obc-small', onClick: () => bySkill(sk.id) }, __('Bekijk de oefeningen →', 'online-basketball-coach'))); }))))) : h(Empty, null, __('De vaardighedenbibliotheek is nog leeg.', 'online-basketball-coach'))),
			cur && cur.light && h('div', { className: 'obc-loading', role: 'status', style: { position: 'fixed', inset: 0, display: 'grid', placeItems: 'center', background: 'rgba(0,0,0,.15)', zIndex: 50 } }, __('Laden…', 'online-basketball-coach')),
			cur && !cur.light && !open.edit && h(ExerciseView, { key: 'v' + cur.id, ctx, d, item: cur, onTag: byTag, addable: !d.is_central, onClose: () => setOpen(null), onEdit: () => setOpen({ id: cur.id, edit: true }), onCopy: () => setOpen({ copy: cur.id, edit: true }), onDelete: () => removeEx(cur), onSkill: bySkill }),
			open && open.edit && open.copy && copyOf && !copyOf.light && h(ExerciseEditor, { key: 'c' + copyOf.id, ctx, d, from: copyOf, onClose: () => setOpen({ id: copyOf.id }), onSaved: (r, id) => { set(r); setOpen(id ? { id } : null); } }),
			open && open.edit && !open.copy && (!open.id || (cur && !cur.light)) && h(ExerciseEditor, { key: 'e' + (open.id || 'new'), ctx, d, item: cur, onClose: () => setOpen(cur ? { id: cur.id } : null), onSaved: (r, id) => { set(r); setOpen(id ? { id } : null); } }),
			importing && h(ExercisePdfImport, { ctx, d, onClose: () => setImporting(false), onDone: (r) => { setImporting(false); if (r) set(r); } }),
			tagAdmin && h(ExerciseTags, { ctx, onClose: () => setTagAdmin(false), onBank: (r) => { set(r); if (tag) setTag(''); } })),
			d.can_edit && h('span', { className: 'obc-inline' }, d.is_central && d.site_admin && h(Btn, { onClick: () => setTagAdmin(true) }, __('Tags beheren', 'online-basketball-coach')), d.can_import_obc && h(Btn, { onClick: () => setObcImp(true) }, __('Oefeningen van onlinebasketballcoach.nl', 'online-basketball-coach')), d.can_import_start && h(Btn, { onClick: () => setStartImp(true) }, __('Startpakket-oefeningen', 'online-basketball-coach')), d.site_admin && h(Btn, { onClick: () => setImporting(true) }, __('Importeren uit pdf', 'online-basketball-coach')), h(Btn, { onClick: () => setXImp(true) }, __('Importeren', 'online-basketball-coach')), (d.site_admin || d.items.some((x) => x.mine)) && h(Btn, { onClick: exportEx }, __('Exporteren', 'online-basketball-coach')), h(Btn, { kind: 'primary', onClick: () => setOpen({ edit: true }) }, __('+ Oefening', 'online-basketball-coach'))));
	}

	/* ---------- exercise import from pdf sheets (Organisatie, Uitvoering, Aandachtspunten, Variatie): text only, read in the browser ---------- */

	let pdfLib = null;
	const vendor = (p) => new URL((CFG.vendorUrl || 'tc-manager/assets/vendor/') + p, document.baseURI).href;
	const loadPdf = () => pdfLib || (pdfLib = import(vendor('pdfjs/pdf.min.js')).then((m) => { m.GlobalWorkerOptions.workerSrc = vendor('pdfjs/pdf.worker.min.js'); return m; }, (e) => { pdfLib = null; throw e; }));
	const PDF_HEADS = {
		organisatie: 'org', opstelling: 'org', setup: 'org', 'set-up': 'org', organisation: 'org', organization: 'org', materiaal: 'org', equipment: 'org',
		uitvoering: 'run', beschrijving: 'run', description: 'run', procedure: 'run', instructions: 'run', instructies: 'run', execution: 'run', drill: 'run', spelverloop: 'run', werkwijze: 'run',
		aandachtspunten: 'points', aandachtspunt: 'points', coachingpoints: 'points', coachingpunten: 'points', keypoints: 'points', teachingpoints: 'points', 'coaching-points': 'points',
		variatie: 'variation', variaties: 'variation', progressie: 'variation', progressies: 'variation', 'variatie/progressie': 'variation', variation: 'variation', variations: 'variation', progression: 'variation', progressions: 'variation',
		vaardigheid: 'skills', vaardigheden: 'skills', gekoppeldevaardigheid: 'skills', gekoppeldevaardigheden: 'skills', skill: 'skills', skills: 'skills', linkedskill: 'skills', linkedskills: 'skills', minimaalaantalspelers: 'players', minimumaantalspelers: 'players', 'min.aantalspelers': 'players', 'min.spelers': 'players', minspelers: 'players', aantalspelers: 'players', minimumspelers: 'players', minimumplayers: 'players', minplayers: 'players', 'min.players': 'players', minimumnumberofplayers: 'players', numberofplayers: 'players', tags: 'tags', tag: 'tags', trefwoorden: 'tags', labels: 'tags', doel: 'goal', doelen: 'goal', doelstelling: 'goal', goal: 'goal', goals: 'goal', objective: 'goal', objectives: 'goal', purpose: 'goal',
	};
	const PDF_FOOT = /^\s*(©|copyright\b|onlinebasketballcoach\.nl)/i;
	const PDF_PAGENO = /^\s*(pagina\s*|page\s*)?\d{1,3}\s*(\/|van|of)\s*\d{1,3}\s*$/i;
	/** What is left of a footer once lines are joined: "… onlinebasketballcoach.nl © 2020 INCITE 2 / 2" or a trailing "1 / 2". */
	const noFoot = (t) => String(t).replace(/\s*(onlinebasketballcoach\.nl\s*)?©.*$/i, '').replace(/\s*onlinebasketballcoach\.nl.*$/i, '').replace(/\s+\d{1,3}\s*\/\s*\d{1,3}\s*$/, '').trim();
	const pdfHead = (t) => PDF_HEADS[t.toLowerCase().replace(/[:\s]+/g, '').replace(/^variatie\/?progressie$/, 'variatie/progressie')] || null;
	/** Minimum number of players from the text: "minimaal 8 spelers", "3-tegen-2" (5), "drie aanvallers … twee verdedigers" (5), "6 spelers". */
	const NUMW = { een: 1, één: 1, one: 1, twee: 2, two: 2, drie: 3, three: 3, vier: 4, four: 4, vijf: 5, five: 5, zes: 6, six: 6, zeven: 7, seven: 7, acht: 8, eight: 8, negen: 9, nine: 9, tien: 10, ten: 10, elf: 11, eleven: 11, twaalf: 12, twelve: 12 };
	const numOf = (w) => (/^\d+$/.test(w) ? parseInt(w, 10) : NUMW[w] || 0);
	function guessPlayers(text) {
		const t = ' ' + String(text || '').toLowerCase().replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ') + ' ';
		const N = '(\\d{1,2}|een|één|one|twee|two|drie|three|vier|four|vijf|five|zes|six|zeven|seven|acht|eight|negen|nine|tien|ten|elf|eleven|twaalf|twelve)';
		const ok = (n) => (n >= 1 && n <= 30 ? n : 0);
		let m = new RegExp('(?:minimaal|minimum|min\\.|ten ?minste|vanaf|at least)\\s*' + N + '\\s*(?:spelers|players|personen)').exec(t);
		if (m && ok(numOf(m[1]))) return numOf(m[1]);
		let best = 0;
		const vs = /(?:^|[^\d])(\d{1,2})\s*-?\s*(?:tegen|on|vs\.?|v)\s*-?\s*(\d{1,2})(?!\d)/g;
		while ((m = vs.exec(t))) best = Math.max(best, ok(parseInt(m[1], 10) + parseInt(m[2], 10)));
		const most = (re) => { let k = 0, x; while ((x = re.exec(t))) k = Math.max(k, numOf(x[1])); return k; };
		const att = most(new RegExp('\\b' + N + '\\s+(?:aanvallers|attackers|offensive players)', 'g'));
		const def = most(new RegExp('\\b' + N + '\\s+(?:verdedigers|defenders|defensive players)', 'g'));
		if (att && def) best = Math.max(best, ok(att + def));
		best = Math.max(best, ok(most(new RegExp('\\b' + N + '\\s+(?:spelers|players)\\b', 'g'))));
		return best || null;
	}
	/** Tags from the pdf as they are (in the club's spelling). Without them: tags the club already uses whose words occur in the exercise (most used first, at most 5), after any Claude suggested. */
	function guessTags(text, known, given, fromAi) {
		const norm = (s) => ' ' + String(s || '').toLowerCase().replace(/<[^>]+>/g, ' ').replace(/[-_/]+/g, ' ').replace(/[^a-z0-9à-ÿ ]+/g, ' ').replace(/\s+/g, ' ').trim() + ' ';
		const t = norm(text);
		const byKey = {};
		known.forEach((k) => { byKey[norm(k.name).trim()] = k.name; byKey[norm(k.name).replace(/ /g, '')] = k.name; });
		const out = [];
		const same = (x) => norm(x).replace(/ /g, '');
		const add = (name) => { if (name && out.map(same).indexOf(same(name)) < 0) out.push(name); };
		(given || []).forEach((g) => add(byKey[norm(g).trim()] || byKey[norm(g).replace(/ /g, '')] || String(g).trim()));
		// "Fast Break" also finds fastbreak and fast-break: spaces inside a tag are optional.
		if (given && given.length && !fromAi) return out.slice(0, 12);
		known.forEach((k) => { const w = norm(k.name).trim(); if (w.length >= 3 && out.length < 5 && new RegExp(' ' + w.split(' ').map((x) => x.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')).join(' ?') + ' ').test(t)) add(k.name); });
		return out.slice(0, 8);
	}
	/** Phase from words in the sheet; the TC checks it in the preview. */
	function guessPhase(text) {
		const t = text.toLowerCase();
		if (/defensive transition|transitie naar verdediging|omschakel\w*[^.]{0,40}(defen|verdedig)|terugverdedig/.test(t)) return 'to_defense';
		if (/offensive transition|fast ?break|transitie naar aanval|omschakel\w*[^.]{0,40}(offen|aanval)|outlet|snelle aanval/.test(t)) return 'to_attack';
		if (/defen|verdedig|help.?side|close.?out|box.?out|rebound/.test(t)) return 'defense';
		if (/aanval|offen|schiet|shoot|lay.?up|pass|drive|screen|dribbel/.test(t)) return 'attack';
		return 'all';
	}
	/** Text items with positions → exercise fields. Each item belongs to the nearest heading above it in the same column. */
	function parseExerciseItems(raw, fname, imgY) {
		// Footer: a copyright line (with everything on its row) and page numbers like "1 / 2" never belong to the exercise.
		const foot = raw.filter((i) => PDF_FOOT.test(i.s)).map((i) => Math.round(i.y));
		const items = [].concat(...raw.filter((i) => foot.indexOf(Math.round(i.y)) < 0 && !PDF_PAGENO.test(i.s)).map((i) => { const m = /^([^:]{2,40}):\s*(\S.*)$/.exec(i.s); return m && ['skills', 'players', 'tags'].indexOf(pdfHead(m[1])) >= 0 ? [Object.assign({}, i, { s: m[1] + ':' }), Object.assign({}, i, { s: m[2], x: i.x + 1 })] : [i]; }));
		const titleItem = items.find((i) => /\[id:\s*\d+\]/i.test(i.s)) || items.slice().sort((a, b) => b.h - a.h || b.y - a.y)[0];
		if (!titleItem) return null;
		const heads = items.filter((i) => i !== titleItem && pdfHead(i.s)).map((i) => ({ key: pdfHead(i.s), label: i.s.replace(/:$/, ''), x: i.x, y: i.y }));
		const anchors = heads.concat([{ key: 'goal', label: '', x: titleItem.x, y: titleItem.y, title: true }]);
		const sec = new Map();
		items.forEach((i) => {
			if (i === titleItem || pdfHead(i.s)) return;
			let best = null;
			anchors.forEach((a) => { if ((a.y > i.y + 1 && a.x <= i.x + 8) || (['skills', 'players', 'tags'].indexOf(a.key) >= 0 && Math.abs(a.y - i.y) < 2 && a.x < i.x)) { const d = a.y - i.y; if (!best || d < best.d - 0.5 || (Math.abs(d - best.d) <= 0.5 && a.x > best.a.x)) best = { a, d }; } });
			const a = best ? best.a : anchors[anchors.length - 1];
			if (!sec.has(a)) sec.set(a, []);
			sec.get(a).push(i);
		});
		const linesOf = (a) => {
			const list = (sec.get(a) || []).slice().sort((p, q) => q.y - p.y || p.x - q.x);
			const rows = [];
			list.forEach((i) => { const r = rows[rows.length - 1]; if (r && Math.abs(r.y - i.y) < 2) r.s += ' ' + i.s; else rows.push({ s: i.s, x: i.x, y: i.y }); });
			const out = [];
			rows.forEach((r) => {
				const prev = out[out.length - 1];
				if (prev && /^[a-zà-ÿ(]/.test(r.s) && !/[.!?:]$/.test(prev.s)) prev.s += ' ' + r.s;
				else out.push({ s: r.s, bullet: !a.title && r.x - a.x >= 18 });
			});
			return out.map((l) => ({ bullet: l.bullet, s: noFoot(l.s) })).filter((l) => l.s).map((l) => (l.bullet ? '• ' : '') + l.s);
		};
		const by = (k) => anchors.filter((a) => a.key === k);
		// Several Uitvoering / Execution blocks are the steps of one drill, top to bottom over the pages: numbered.
		const block = (k, titled) => { const list = by(k).sort((p, q) => q.y - p.y || p.x - q.x); return list.map((a, n) => (titled ? ['## ' + a.label + (k === 'run' && list.length > 1 ? ' ' + (n + 1) : '')].concat(linesOf(a)) : linesOf(a)).join('\n')).filter((t) => t.trim()).join('\n\n'); };
		const known = ['goal', 'org', 'run', 'points', 'variation', 'tags', 'skills', 'players'];
		const extra = heads.filter((a) => known.indexOf(a.key) < 0).map((a) => ['## ' + a.label].concat(linesOf(a)).join('\n'));
		const title = titleItem.s.replace(/\s*\[id:\s*\d+\]\s*/i, ' ').trim() || fname.replace(/\.pdf$/i, '');
		const goal = by('goal').map((a) => linesOf(a).join(' ')).join(' ').replace(/^• /, '').trim();
		// Organisatie is the set-up (Opstelling), each Uitvoering a step of how it goes (Zo gaat het). Both go in the
		// description under those headings, and each is also the caption of its drawing: as many pictures as blocks, in
		// order; else each picture takes the nearest block whose heading is above (or level with) its top. The set-up's
		// caption starts with "Opstelling:", as in the exercises the TC makes.
		const orgs = by('org').sort((p, q) => q.y - p.y || p.x - q.x);
		const runs = by('run').sort((p, q) => q.y - p.y || p.x - q.x);
		const steps = orgs.concat(runs).sort((p, q) => q.y - p.y || p.x - q.x);
		const plain = (st) => linesOf(st).map((l) => l.replace(/^•\s*/, '')).join(' ').replace(/\s+/g, ' ').trim();
		const captions = []; const used = new Set();
		if (imgY && imgY.length && steps.length) {
			const pick = imgY.length === steps.length ? imgY.map((y, k) => steps[k]) : imgY.map((y) => steps.filter((st) => st.y >= y - 24).sort((p, q) => p.y - q.y)[0] || null);
			pick.forEach((st, k) => { if (!st || used.has(st)) return; const t = plain(st); if (t) { captions[k] = ((st.key === 'org' ? __('Opstelling', 'online-basketball-coach') + ': ' : '') + t).slice(0, 1000); used.add(st); } });
		}
		const part = (list, label) => list.map((a, n) => { const l = linesOf(a); return l.length ? ['## ' + label + (list.length > 1 ? ' ' + (n + 1) : '')].concat(l).join('\n') : ''; }).filter(Boolean).join('\n\n');
		const description = [part(orgs, __('Opstelling', 'online-basketball-coach')), part(runs, __('Zo gaat het', 'online-basketball-coach'))].concat(extra).filter(Boolean).join('\n\n');
		const variation = block('variation', false);
		const effect = block('points', false);
		const tags = by('tags').map((a) => linesOf(a).join(', ')).join(', ').split(/[,;•]+/).map((x) => x.trim()).filter((x) => x && x.length <= 40);
		const skillNames = by('skills').map((a) => linesOf(a).join(', ')).join(', ').split(/[,;•]+/).map((x) => x.trim()).filter((x) => x && x.length <= 80);
		const pm = /\d{1,2}/.exec(by('players').map((a) => linesOf(a).join(' ')).join(' '));
		const minPlayers = pm && +pm[0] >= 1 && +pm[0] <= 30 ? +pm[0] : null;
		return { file: fname, title, captions, tags, skillNames, min_players: minPlayers, goal: goal ? linesHtml(goal) : '', description: linesHtml(description), variation: linesHtml(variation), coaching: linesHtml(effect), effect: '', question: '', phase: guessPhase([title, goal, description].join(' ')) };
	}
	/**
	 * Pictures on a pdf page (drawings): position from the operator list, small ones (logos) and full-page backgrounds
	 * skipped. The picture itself comes from pdf.js's decoded image objects; no page rendering needed.
	 */
	async function pdfPageImages(lib, page) {
		const O = lib.OPS, ops = await page.getOperatorList(), vp = page.getViewport({ scale: 1 });
		const mul = (m, c) => [m[0] * c[0] + m[1] * c[2], m[0] * c[1] + m[1] * c[3], m[2] * c[0] + m[3] * c[2], m[2] * c[1] + m[3] * c[3], m[4] * c[0] + m[5] * c[2] + c[4], m[4] * c[1] + m[5] * c[3] + c[5]];
		let ctm = [1, 0, 0, 1, 0, 0]; const stack = [], found = [];
		ops.fnArray.forEach((fn, i) => {
			const a = ops.argsArray[i];
			if (fn === O.save) stack.push(ctm);
			else if (fn === O.restore) ctm = stack.pop() || ctm;
			else if (fn === O.transform) ctm = mul(a, ctm);
			else if (fn === O.paintFormXObjectBegin) { stack.push(ctm); if (a && a[0] && a[0].length === 6) ctm = mul(a[0], ctm); }
			else if (fn === O.paintFormXObjectEnd) ctm = stack.pop() || ctm;
			else if (fn === O.paintImageXObject || fn === O.paintInlineImageXObject) {
				const pts = [[0, 0], [1, 0], [0, 1], [1, 1]].map(([u, v]) => vp.convertToViewportPoint(ctm[0] * u + ctm[2] * v + ctm[4], ctm[1] * u + ctm[3] * v + ctm[5]));
				const w = Math.max(...pts.map((p) => p[0])) - Math.min(...pts.map((p) => p[0])), hh = Math.max(...pts.map((p) => p[1])) - Math.min(...pts.map((p) => p[1]));
				const key = fn === O.paintImageXObject ? a[0] : a[0];
				if (w > vp.width * 0.2 && hh > vp.height * 0.1 && w * hh < vp.width * vp.height * 0.85 && !found.some((f) => f.key === key)) found.push({ key, inline: fn === O.paintInlineImageXObject, top: Math.max(...[[0, 0], [1, 0], [0, 1], [1, 1]].map(([u, v]) => ctm[1] * u + ctm[3] * v + ctm[5])) });
			}
		});
		const getObj = (id) => new Promise((resolve) => {
			const src = String(id).indexOf('g_') === 0 ? page.commonObjs : page.objs;
			const t = setTimeout(() => resolve(null), 8000);
			try { src.get(id, (o) => { clearTimeout(t); resolve(o); }); } catch (x) { clearTimeout(t); resolve(null); }
		});
		const out = [];
		for (const f of found.slice(0, 6)) {
			const o = f.inline ? f.key : await getObj(f.key);
			if (!o || !o.width || !o.height) continue;
			const c = document.createElement('canvas'); c.width = o.width; c.height = o.height;
			const x = c.getContext('2d'); x.fillStyle = '#fff'; x.fillRect(0, 0, c.width, c.height);
			if (o.bitmap) x.drawImage(o.bitmap, 0, 0);
			else if (o.data) {
				const id = x.createImageData(o.width, o.height), src = o.data, dst = id.data, n = o.width * o.height;
				if (o.kind === 3 || src.length === n * 4) dst.set(src.subarray(0, n * 4));
				else if (o.kind === 2 || src.length === n * 3) { for (let i = 0, j = 0; i < n; i++, j += 3) { dst[i * 4] = src[j]; dst[i * 4 + 1] = src[j + 1]; dst[i * 4 + 2] = src[j + 2]; dst[i * 4 + 3] = 255; } }
				else continue;
				x.putImageData(id, 0, 0);
			} else continue;
			out.push({ src: await dgImageUrl(c.toDataURL('image/png')), top: f.top });
		}
		return out;
	}

	/** Text items and pictures per page (at most 100 pages, pictures only when diagrams are on). */
	async function readPdfPages(file, withImages) {
		const lib = await loadPdf();
		const doc = await lib.getDocument({ data: new Uint8Array(await file.arrayBuffer()), isEvalSupported: false }).promise;
		const pages = [];
		for (let p = 1; p <= Math.min(doc.numPages, 100); p++) {
			const page = await doc.getPage(p);
			const pg = { n: p, items: [], images: [] };
			if (withImages) { try { const im = await pdfPageImages(lib, page); pg.images = im.map((x) => x.src); pg.imageY = im.map((x) => x.top - (p - 1) * 10000); } catch (x) { /* text only */ } }
			const tc = await page.getTextContent();
			tc.items.forEach((i) => { const s = String(i.str || '').replace(/\s+/g, ' ').trim(); if (s) pg.items.push({ s, x: i.transform[4], y: i.transform[5] - (p - 1) * 10000, h: i.height || Math.abs(i.transform[3]) }); });
			pages.push(pg);
		}
		return pages;
	}
	/**
	 * Without Claude: exercises from the text. A page with an Organisatie / Setup heading starts an exercise (pdfs without
	 * one: a page with its own headings), the pages after it belong to it; no headings at all: the
	 * whole pdf is one exercise. Scanned pdfs (no text) give nothing.
	 */
	function parsePdfPages(pages, fname) {
		const heads = (pg) => pg.items.filter((i) => pdfHead(i.s)).length;
		// Sheets of onlinebasketballcoach.nl: every drill has exactly one Organisatie / Organization (the setup); the
		// Uitvoering / Execution blocks after it, on the same page or the next ones, are the next steps of that drill.
		// So when the pdf has an Organisatie heading, only a page with one starts a new exercise.
		const orgs = (pg) => pg.items.filter((i) => pdfHead(i.s) === 'org').length;
		const byOrg = pages.some((pg) => orgs(pg) > 0);
		const starts = (pg) => (byOrg ? orgs(pg) > 0 : heads(pg) >= 2);
		const groups = [];
		pages.forEach((pg) => { if (!groups.length || starts(pg)) groups.push([pg]); else groups[groups.length - 1].push(pg); });
		// Several exercises: one each; leading pages before the first one (cover, contents) drop out.
		const headed = groups.filter((g) => starts(g[0]));
		if (headed.length < 2) { const m = parseDrillMarkers(pages, fname); if (m.length >= 2) return m; }
		const list = headed.length > 1 ? headed : [pages];
		return list.map((g, k) => {
			const items = [].concat(...g.map((pg) => pg.items));
			if (!items.length) return null;
			const r = parseExerciseItems(items, list.length > 1 ? fname.replace(/\.pdf$/i, '') + ' ' + (k + 1) : fname, [].concat(...g.map((pg) => pg.imageY || [])));
			if (r) r.file = fname;
			if (r) { r.images = [].concat(...g.map((pg) => pg.images)).slice(0, 12); r.pages = g.map((pg) => pg.n); }
			return r;
		}).filter(Boolean);
	}
	/** Pictures of a page go to the exercises on it: one each when the numbers match, else all to the first. */
	function pdfSharePictures(list, pages) {
		pages.forEach((pg) => {
			const on = list.filter((x) => (x.pages || []).indexOf(pg.n) >= 0);
			if (!on.length || !pg.images.length) return;
			if (on.length === pg.images.length) on.forEach((x, i) => x.images.push(pg.images[i]));
			else on[0].images.push(...pg.images);
		});
		list.forEach((x) => { x.images = x.images.slice(0, 12); });
	}
	/**
	 * Clinic notes, newsletters, books: drills in running text, each starting with "Drill: …", "Drill 3 – …",
	 * "Oefening: …" or a larger heading with the word drill/oefening in it. Each marker starts an exercise that runs
	 * to the next marker (or a larger non-drill heading). The text goes to Beschrijving with its bullets; the
	 * pictures of its pages come along.
	 */
	function parseDrillMarkers(pages, fname) {
		const lines = [];
		pages.forEach((pg) => {
			const rows = [];
			pg.items.slice().sort((a, b) => b.y - a.y || a.x - b.x).forEach((i) => { const r = rows[rows.length - 1]; if (r && Math.abs(r.y - i.y) < 2) { r.s += (/[\s-]$/.test(r.s) ? '' : ' ') + i.s; r.h = Math.max(r.h, i.h); } else rows.push({ s: i.s, x: i.x, y: i.y, h: i.h, page: pg.n }); });
			lines.push(...rows);
		});
		// Running headers and footers (the same text on three or more pages) are left out.
		const seen = {};
		lines.forEach((l) => { const k = l.s.toLowerCase(); seen[k] = seen[k] || new Set(); seen[k].add(l.page); });
		const all = lines.slice();
		lines.length = 0;
		all.filter((l) => seen[l.s.toLowerCase()].size < 3 || l.s.length < 4).forEach((l) => lines.push(l));
		if (!lines.length) return [];
		const hs = lines.map((l) => l.h).sort((a, b) => a - b), body = hs[Math.floor(hs.length / 2)] || 10;
		const MARK = /^(?:drill|oefening|exercise|spelvorm)\s*(?:#?\s*\d+)?\s*[:.\-–—]\s*(\S.{1,90})$/i;
		// A marker: "Drill: …", or a short title-like line with drill/oefening in it (larger, or a heading of at most 8 words).
		const words = (l) => l.s.split(/\s+/).length;
		const bigHead = (l) => l.h >= body * 1.3 && l.s.length >= 6 && l.s.length <= 80 && /[a-zà-ÿ]{3,}/i.test(l.s) && !/[.!?,;]$/.test(l.s);
		// A marker: "Drill: …"; a short title-like line with drill/oefening in it; or a large heading in capitals (a drill name).
		const isMark = (l) => MARK.test(l.s)
			|| (l.s.length <= 70 && /\b(drill|oefening|spelvorm)\b/i.test(l.s) && !/[.!?,;:]$/.test(l.s) && /^[A-Z0-9“"]/.test(l.s) && (l.h >= body * 1.15 || words(l) <= 6))
			|| (bigHead(l) && words(l) <= 6 && l.s === l.s.toUpperCase());
		const isHead = bigHead;
		const out = [];
		let cur = null;
		const close = () => { if (cur && cur.lines.length) out.push(cur); cur = null; };
		lines.forEach((l) => {
			if (isMark(l)) { close(); const m = MARK.exec(l.s); cur = { title: (m ? m[1] : l.s).replace(/^[“"'‘]+|[”"'’]+$/g, '').trim(), pages: [l.page], lines: [] }; return; }
			if (!cur) return;
			if (isHead(l)) { close(); return; }
			if (cur.pages.indexOf(l.page) < 0) cur.pages.push(l.page);
			cur.lines.push(l);
		});
		close();
		const bullet = /^(?:[-–•▪◦●]\s*|[oO]\s+|[\uf0b7\uf0a7]\s*|\d+[.)]\s+)(?=\S)/;
		const list = out.map((d) => {
			const txt = [];
			d.lines.forEach((l) => {
				const b = bullet.test(l.s), t = l.s.replace(bullet, '').trim();
				if (!t) return;
				const prev = txt[txt.length - 1];
				if (prev && !b && /^[a-zà-ÿ(]/.test(t) && !/[.!?:]$/.test(prev)) txt[txt.length - 1] = prev + ' ' + t;
				else txt.push((b ? '• ' : '') + t);
			});
			const text = txt.join('\n');
			return { file: fname, title: d.title.slice(0, 160) || fname, goal: '', description: linesHtml(text), variation: '', coaching: '', effect: '', question: '', phase: guessPhase(d.title + ' ' + text), images: [], pages: d.pages };
		});
		pdfSharePictures(list, pages);
		return list;
	}
	/** With Claude: any layout, several exercises per pdf, scanned pages too. Pictures go to the exercise on their page. */
	async function readPdfAi(ctx, file, pages, progress) {
		const n = Math.max(1, (pages || []).length), CH = 12, found = [];
		let token = null;
		for (let from = 1; from <= n; from += CH) {
			const to = Math.min(n, from + CH - 1), last = to >= n;
			if (progress) progress(n > CH ? sprintf(__('%1$s: pagina %2$d–%3$d van %4$d lezen…', 'online-basketball-coach'), file.name, from, to, n) : sprintf(__('%s lezen…', 'online-basketball-coach'), file.name));
			const fd = new FormData();
			if (token) fd.append('token', token); else fd.append('file', file, file.name);
			fd.append('from', from); fd.append('to', n > CH ? to : 100); if (last) fd.append('last', 1);
			const part = await wp.apiFetch({ path: CFG.base + ctx.base + '/exercises/read-pdf', method: 'POST', body: fd });
			token = part.token;
			part.exercises.forEach((x) => { if (!found.some((y) => y.title.trim().toLowerCase() === x.title.trim().toLowerCase())) found.push(x); });
		}
		if (!found.length) throw new Error(__('Geen oefeningen gevonden.', 'online-basketball-coach'));
		const r = { exercises: found };
		const list = r.exercises.map((x) => ({ file: file.name, title: x.title, goal: x.goal ? linesHtml(x.goal) : '', description: linesHtml(x.description), variation: linesHtml(x.variation), coaching: x.coaching ? linesHtml(x.coaching) : '', effect: x.effect ? linesHtml(x.effect) : '', question: x.question ? linesHtml(x.question) : '', phase: x.phase, min_players: x.min_players, intensity: x.intensity, skill_ids: x.skill_ids || [], category_ids: x.category_ids || [], tags: x.tags || [], pages: x.pages || [], images: [], ai: true }));
		pdfSharePictures(list, pages || []);
		return list;
	}

	/** Does this text read as English rather than Dutch? (common words of both languages counted) */
	const PDF_EN = new Set('the and with players player ball each from after then should will are this that they their when must into your you while first second next'.split(' '));
	const PDF_NL = new Set('de het een en met spelers speler bal elke van na dan moet zijn dit dat ze hun als in je jij terwijl eerst tweede volgende naar bij voor'.split(' '));
	function pdfLooksEnglish(r) {
		const words = [r.title, r.goal, r.description, r.variation, r.coaching, (r.captions || []).join(' ')].join(' ').replace(/<[^>]+>/g, ' ').toLowerCase().match(/[a-zà-ÿ]+/g) || [];
		let en = 0, nl = 0;
		words.forEach((w) => { if (PDF_EN.has(w)) en++; else if (PDF_NL.has(w)) nl++; });
		return en >= 3 && en > nl;
	}
	/**
	 * On a Dutch site, exercises read without Claude from an English pdf are translated right away (with Claude,
	 * in parts of 8). Without Claude, or when translating fails, they stay as they are, with a note.
	 */
	function pdfTranslate(ctx, d, list, progress) {
		if (d.content_lang !== 'nl') return Promise.resolve(list);
		const todo = list.filter((r) => r && !r.failed && !r.ai && pdfLooksEnglish(r));
		if (!todo.length) return Promise.resolve(list);
		if (!d.translate) {
			todo.forEach((r) => { r.note = __('Deze oefening is in het Engels. Vertalen gaat met Claude; de sitebeheerder zet daarvoor een Anthropic API-sleutel in wp-admin onder Basketball Coach.', 'online-basketball-coach'); });
			return Promise.resolve(list);
		}
		const FIELDS = ['title', 'goal', 'description', 'variation', 'coaching', 'effect', 'question'];
		const parts = [];
		for (let i = 0; i < todo.length; i += 8) parts.push(todo.slice(i, i + 8));
		return parts.reduce((p, part, k) => p.then(() => {
			if (progress) progress(parts.length > 1 ? sprintf(__('Vertalen naar het Nederlands (%1$d van %2$d)…', 'online-basketball-coach'), k + 1, parts.length) : __('Vertalen naar het Nederlands…', 'online-basketball-coach'));
			const data = { exercises: part.map((r) => { const o = { captions: r.captions || [], tags: r.tags || [] }; FIELDS.forEach((f) => { o[f] = r[f] || ''; }); return o; }) };
			return api(ctx.base + '/exercises/translate', { method: 'POST', data }).then((res) => {
				(res.exercises || []).forEach((t, i) => {
					const r = part[i];
					if (!r || !t) return;
					FIELDS.forEach((f) => { if (typeof t[f] === 'string') r[f] = t[f]; });
					if (Array.isArray(t.captions) && r.captions) r.captions = t.captions;
					if (Array.isArray(t.tags) && r.tags) r.tags = t.tags.filter(Boolean);
					r.translated = true;
				});
			}, (e) => { part.forEach((r) => { r.note = sprintf(__('Niet vertaald (%s); de tekst staat er in het Engels.', 'online-basketball-coach'), (e && e.message) || __('fout', 'online-basketball-coach')); }); });
		}), Promise.resolve()).then(() => list);
	}

	/** Several pdf sheets at once: preview per exercise (title, phase, what goes where), then add the chosen ones. */
	function ExercisePdfImport({ ctx, d, onClose, onDone }) {
		const [rows, setRows] = useState([]);
		const [reading, setReading] = useState(false);
		const [busy, setBusy] = useState(false);
		const [err, setErr] = useState(null);
		const [open, setOpen] = useState(null);
		const have = d.items.map((x) => x.title.trim().toLowerCase());
		const pick = (e) => {
			const files = Array.from(e.target.files || []).filter((f) => /\.pdf$/i.test(f.name)).slice(0, 20);
			e.target.value = '';
			if (!files.length) return;
			setReading(true); setErr(null);
			const tagCount = {};
		d.items.forEach((x) => (x.tags || []).forEach((t) => { const k = t.toLowerCase(); tagCount[k] = tagCount[k] || { name: t, n: 0 }; tagCount[k].n++; }));
		const knownTags = Object.keys(tagCount).map((k) => tagCount[k]).sort((a, b) => b.n - a.n);
		const mark = (r) => {
			if (r.failed) return r;
			const all = [r.title, r.goal, r.description, (r.captions || []).join(' '), r.coaching, r.variation].join(' ');
			const tags = guessTags(all, knownTags, r.tags, r.ai);
			const players = r.min_players || guessPlayers([r.title, r.description, (r.captions || []).join(' ')].join(' '));
			const key = (x) => String(x || '').toLowerCase().replace(/[^a-z0-9à-ÿ]+/g, '');
			const ids = (r.skill_ids || []).slice(), missing = [];
			(r.skillNames || []).forEach((nm) => { const sk = (d.skills || []).find((x) => key(x.title) === key(nm)); if (sk) { if (ids.indexOf(sk.id) < 0) ids.push(sk.id); } else missing.push(nm); });
			if (missing.length) r.note = (r.note ? r.note + ' ' : '') + sprintf(__('Vaardigheid niet gevonden in de vaardighedenbank: %s', 'online-basketball-coach'), missing.join(', '));
			return Object.assign(r, { skill_ids: ids, on: have.indexOf(r.title.trim().toLowerCase()) < 0, dup: have.indexOf(r.title.trim().toLowerCase()) >= 0, tags, tagText: tags.join(', '), min_players: players || null });
		};
			const one = (f) => readPdfPages(f, d.diagrams).then((pages) => (d.pdf_ai
				? readPdfAi(ctx, f, pages, setStep).catch((x) => parsePdfPages(pages, f.name).map((r) => Object.assign(r, { note: sprintf(__('Gelezen zonder Claude (%s); kijk de indeling na.', 'online-basketball-coach'), (x && x.message) || __('fout', 'online-basketball-coach')) })))
				: Promise.resolve(parsePdfPages(pages, f.name))).then((list) => pdfTranslate(ctx, d, list, setStep)))
				.then((list) => (list.length ? list.map(mark) : [{ file: f.name, failed: true }]), () => [{ file: f.name, failed: true }]);
			files.reduce((p, f, k) => p.then((acc) => { setStep(sprintf(__('%1$s lezen (%2$d van %3$d)…', 'online-basketball-coach'), f.name, k + 1, files.length)); return one(f).then((r) => acc.concat(r)); }), Promise.resolve([]))
				.then((list) => { setRows(rows.concat(list)); setReading(false); setStep(''); }, (x) => { setReading(false); setStep(''); setErr({ message: __('De pdf-lezer kon niet worden geladen.', 'online-basketball-coach') + (x && x.message ? ' ' + x.message : '') }); });
		};
		const upd = (n, patch) => setRows(rows.map((r, i) => (i === n ? Object.assign({}, r, patch) : r)));
		const chosen = rows.filter((r) => r.on && !r.failed && r.title.trim());
		const [step, setStep] = useState('');
		const useAi = d.ai;
		const total = chosen.reduce((n, r) => n + (r.images ? r.images.length : 0), 0);
		/* Each picture: empty diagram with underlay; with recognition on, Claude fills in players and lines. A failed picture stays an underlay. */
		const drawings = (r, counter) => (r.images || []).reduce((p, src, k) => p.then((list) => {
			const base = { caption: (r.captions && r.captions[k]) || '', field: { size: 'half', margin: false }, objects: [], underlay: { src, opacity: 0.5, scale: 1, dx: 0, dy: 0 } };
			if (!useAi) return list.concat([base]);
			counter.n++; setStep(sprintf(__('Tekening %1$d van %2$d herkennen…', 'online-basketball-coach'), counter.n, total));
			return dgRecognize(ctx, src).then((dg) => list.concat([Object.assign(base, { field: dg.field, objects: dg.objects, underlay: Object.assign(base.underlay, { opacity: 0.35 }) })]), (e) => { counter.fail++; counter.msg = (e && e.message) || ''; return list.concat([base]); });
		}), Promise.resolve([]));
		const save = () => {
			setBusy(true); setErr(null);
			let last = null; let done = 0; const failed = []; const counter = { n: 0, fail: 0, msg: '' };
			chosen.reduce((p, r) => p.then(() => (d.diagrams ? drawings(r, counter) : Promise.resolve([])).then((dgs) => { setStep(sprintf(__('%s opslaan…', 'online-basketball-coach'), r.title)); return api(ctx.base + '/exercises', { method: 'POST', data: Object.assign({ title: r.title.trim(), phase: r.phase, goal: r.goal, description: r.description, variation: r.variation, effect: r.effect, coaching: r.coaching || '', question: r.question || '' }, r.skill_ids && r.skill_ids.length ? { skill_ids: r.skill_ids } : {}, r.category_ids && r.category_ids.length ? { category_ids: r.category_ids } : {}, r.min_players ? { min_players: r.min_players } : {}, r.intensity ? { intensity: r.intensity } : {}, (r.tagText || '').trim() ? { tags: r.tagText.split(',').map((t) => t.trim()).filter(Boolean).slice(0, 12) } : {}, dgs.length ? { diagrams: dgs } : {}) }); }).then((x) => { last = x; done++; }, (e) => { failed.push(r.title + ': ' + (e && e.message ? e.message : '')); })), Promise.resolve())
				.then(() => { setBusy(false); setStep(''); if (counter.fail) failed.push(sprintf(__('%1$d tekening(en) niet herkend; die staan als onderlegger klaar om over te trekken. %2$s', 'online-basketball-coach'), counter.fail, counter.msg)); if (failed.length) window.alert(sprintf(__('%1$d toegevoegd. Niet gelukt:\n%2$s', 'online-basketball-coach'), done, failed.join('\n'))); onDone(last); });
		};
		const field = (label, text) => h('div', { style: { display: 'flex', flexDirection: 'column', gap: '2px' } }, h('span', { className: 'obc-dialog__label' }, label), exPlain(text) ? h('div', { className: 'obc-wiki obc-small', dangerouslySetInnerHTML: { __html: text } }) : h('span', { className: 'obc-muted obc-small' }, __('Leeg', 'online-basketball-coach')));
		return h(Dialog, {
			title: __('Oefeningen importeren uit pdf', 'online-basketball-coach'), onClose,
			foot: h(Fragment, null, h('span', { style: { flex: 1 } }), h(Btn, { kind: 'ghost', onClick: onClose }, __('Annuleren', 'online-basketball-coach')),
				busy && step && h('span', { className: 'obc-muted obc-small', role: 'status' }, step),
				h(Btn, { kind: 'primary', disabled: busy || !chosen.length, onClick: save }, busy ? __('Bezig…', 'online-basketball-coach') : plural(chosen.length, __('%d oefening toevoegen', 'online-basketball-coach'), __('%d oefeningen toevoegen', 'online-basketball-coach')))),
		},
			h('div', { className: 'obc-dialog__body obc-dialog__body--single' },
				h('div', { className: 'obc-stack' },
					h('p', { className: 'obc-hint', style: { margin: 0 } }, (d.pdf_ai
						? __('Kies een of meer pdf’s met oefeningen, in elke opmaak en taal; ook gescande bladen en pdf’s met meerdere oefeningen. Claude leest de pdf en zet elke oefening klaar in het Nederlands: doel, beschrijving, variatie, aandachtspunten, spelmoment en een voorstel voor vaardigheden en leeftijd.', 'online-basketball-coach')
						: __('Kies een of meer pdf’s met oefeningen. De tekst wordt per kop overgenomen (Doel, Organisatie, Uitvoering, Aandachtspunten, Variatie, ook de Engelse koppen); een nieuwe oefening begint bij Organisatie, de Uitvoering-blokken daarna zijn de volgende stappen van dezelfde oefening. Gescande pdf’s (zonder tekst) kunnen alleen worden gelezen als de platformbeheerder Claude heeft ingesteld.', 'online-basketball-coach'))
						+ ' ' + (d.diagrams ? (d.ai ? __('Tekeningen worden herkend en nagemaakt als bewerkbaar diagram; de afbeelding blijft als onderlegger staan zodat je het kunt controleren.', 'online-basketball-coach') : __('Tekeningen komen als diagram met de afbeelding als onderlegger; open het diagram en trek de afbeelding over, dan is hij bewerkbaar.', 'online-basketball-coach')) : __('Tekeningen worden niet overgenomen.', 'online-basketball-coach')) + ' ' + __('Kijk alles na voordat je toevoegt.', 'online-basketball-coach')),
					h(ErrorNote, { error: err, onClose: () => setErr(null) }),
					h('label', { className: 'obc-field' }, h('span', { className: 'obc-field__label' }, __('Pdf-bestanden', 'online-basketball-coach')), h('input', { type: 'file', accept: '.pdf,application/pdf', multiple: true, disabled: reading || busy, onChange: pick })),
					reading && h('div', { className: 'obc-stack', style: { gap: '6px' } }, h(Loading), step && h('span', { className: 'obc-muted obc-small', role: 'status' }, step), d.pdf_ai && h('span', { className: 'obc-muted obc-small' }, __('Claude leest elke pdf; dat duurt per pdf een halve tot enkele minuten.', 'online-basketball-coach'))),
					rows.length > 0 && h(Card, { pad: false }, h('ul', { className: 'obc-list', style: { margin: 0 } }, rows.map((r, n) => h('li', { key: n, style: { padding: '12px 16px', borderBottom: '1px solid var(--obc-line)', display: 'flex', flexDirection: 'column', gap: '8px' } },
						r.failed ? h('span', { className: 'obc-small' }, h(Badge, { tone: 'error' }, __('Niet gelezen', 'online-basketball-coach')), ' ', r.file, ' · ', d.pdf_ai ? __('Geen oefeningen gevonden in deze pdf.', 'online-basketball-coach') : __('Geen tekst gevonden in deze pdf (gescand?).', 'online-basketball-coach'))
							: h(Fragment, null,
								h('div', { style: { display: 'flex', gap: '10px', alignItems: 'center', flexWrap: 'wrap' } },
									h('input', { type: 'checkbox', checked: r.on, onChange: (e) => upd(n, { on: e.target.checked }), 'aria-label': sprintf(__('%s importeren', 'online-basketball-coach'), r.title), style: { width: '18px', height: '18px', margin: 0 } }),
									h('input', { className: 'obc-input', value: r.title, maxLength: 160, onChange: (e) => upd(n, { title: e.target.value }), 'aria-label': __('Naam', 'online-basketball-coach'), style: { flex: '1 1 220px', minWidth: 0 } }),
									h('select', { className: 'obc-input', value: r.phase, onChange: (e) => upd(n, { phase: e.target.value }), 'aria-label': __('Spelmoment', 'online-basketball-coach'), style: { width: 'auto' } }, d.phases.map((p) => h('option', { key: p.key, value: p.key }, p.name))),
									h(Btn, { size: 'sm', kind: 'ghost', onClick: () => setOpen(open === n ? null : n), 'aria-expanded': open === n }, open === n ? __('Verbergen', 'online-basketball-coach') : __('Bekijken', 'online-basketball-coach'))),
								h('span', { className: 'obc-muted obc-small' }, r.file, r.pages && r.pages.length > 0 && ' · ' + (r.pages.length === 1 ? sprintf(__('pagina %d', 'online-basketball-coach'), r.pages[0]) : sprintf(__('pagina %1$d–%2$d', 'online-basketball-coach'), r.pages[0], r.pages[r.pages.length - 1])), d.diagrams && r.images && r.images.length > 0 && ' · ' + plural(r.images.length, __('%d tekening', 'online-basketball-coach'), __('%d tekeningen', 'online-basketball-coach')), r.dup && h(Fragment, null, ' · ', h(Badge, { tone: 'warn' }, __('Bestaat al', 'online-basketball-coach')))),
								r.translated && h('span', { className: 'obc-small obc-muted' }, __('Vertaald uit het Engels; lees hem even na.', 'online-basketball-coach')),
								r.note && h('span', { className: 'obc-small', style: { color: 'var(--obc-warn)' } }, r.note),
								h('div', { style: { display: 'flex', gap: '10px', flexWrap: 'wrap', alignItems: 'center' } },
									h('label', { className: 'obc-small', style: { display: 'flex', gap: '6px', alignItems: 'center' } }, __('Min. spelers', 'online-basketball-coach'), h('input', { className: 'obc-input', type: 'number', min: 1, max: 30, value: r.min_players || '', onChange: (e) => upd(n, { min_players: e.target.value ? Math.max(1, Math.min(30, parseInt(e.target.value, 10) || 0)) || null : null }), style: { width: '72px' } })),
									h('label', { className: 'obc-small', style: { display: 'flex', gap: '6px', alignItems: 'center', flex: '1 1 280px' } }, __('Tags', 'online-basketball-coach'), h('input', { className: 'obc-input', value: r.tagText || '', maxLength: 300, placeholder: __('Scheid tags met een komma.', 'online-basketball-coach'), onChange: (e) => upd(n, { tagText: e.target.value }), style: { flex: 1, minWidth: 0 } }))),
								((r.skill_ids && r.skill_ids.length) || (r.category_ids && r.category_ids.length)) && h('span', { className: 'obc-small', style: { display: 'flex', gap: '6px', flexWrap: 'wrap', alignItems: 'center' } },
									(r.skill_ids || []).map((id) => { const sk = (d.skills || []).find((x) => x.id === id); return sk ? h('span', { key: 's' + id, className: 'obc-exchip' }, sk.title) : null; }),
									(r.category_ids || []).map((id) => { const c = (d.categories || []).find((x) => x.id === id); return c ? h(Badge, { key: 'c' + id }, c.name) : null; }),
									null),
								open === n && h('div', { style: { display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(220px, 1fr))', gap: '12px', background: 'var(--obc-hover, #f7f8fa)', borderRadius: '10px', padding: '12px' } },
									field(__('Doel', 'online-basketball-coach'), r.goal), field(__('Beschrijving', 'online-basketball-coach'), r.description), field(__('Variatie', 'online-basketball-coach'), r.variation), field(__('Coachingspunten', 'online-basketball-coach'), r.coaching), field(__('Leerdoel', 'online-basketball-coach'), r.effect), r.question && field(__('Decision-making-accent', 'online-basketball-coach'), r.question),
									d.diagrams && r.images && r.images.map((src, k) => h('figure', { key: 'i' + k, style: { margin: 0 } }, h('img', { src, alt: '', style: { width: '100%', border: '1px solid var(--obc-line)', borderRadius: '8px', background: '#fff' } }), r.captions && r.captions[k] && h('figcaption', { className: 'obc-small', style: { marginTop: '4px' } }, r.captions[k]))))))))))));
	}

	/** In a skill: the exercises that train it and their diagrams. */
	function SkillExercises({ ctx, skillId }) {
		const [s] = useLoad(() => api(ctx.base + '/exercises'), [ctx.clubId, skillId]);
		const [open, setOpen] = useState(null);
		const d = useFullExercises(ctx, s.data, s.data && skillId ? s.data.items.filter((x) => x.skill_ids.indexOf(skillId) >= 0).map((x) => x.id).slice(0, 60) : []);
		if (!s.data || !skillId) return null;
		const list = d.items.filter((x) => x.skill_ids.indexOf(skillId) >= 0);
		const diagrams = d.diagrams ? [].concat(...list.map((x) => x.diagrams.map((dg) => ({ dg, x })))) : [];
		const cur = open ? d.items.find((x) => x.id === open) : null;
		return h('section', { style: { display: 'flex', flexDirection: 'column', gap: '10px' } },
			h('h3', { className: 'obc-dialog__label' }, __('Oefeningen', 'online-basketball-coach')),
			list.length ? h('ul', { style: { margin: 0, padding: 0, listStyle: 'none', display: 'flex', flexDirection: 'column', gap: '8px' } }, list.map((x) => h('li', { key: x.id },
				h('button', { type: 'button', className: 'obc-exlink', onClick: () => setOpen(x.id) }, h('strong', null, '→ ' + x.title), x.goal && h('span', { className: 'obc-muted obc-small' }, exPlain(x.goal))))))
				: h('p', { className: 'obc-muted', style: { margin: 0 } }, __('Nog geen oefening bij deze vaardigheid.', 'online-basketball-coach'), ' ', h('a', { href: '#/oefeningen' }, __('Naar Oefeningen', 'online-basketball-coach'))),
			diagrams.length > 0 && h(DiagramGrid, { list: diagrams.map((z) => z.dg), zoomable: true, source: (dg, i) => sprintf(__('Uit oefening: %s', 'online-basketball-coach'), diagrams[i].x.title) }),
			cur && h(ExerciseView, { ctx, d, item: cur, addable: true, onClose: () => setOpen(null) }));
	}

	/* ---------------- Video's: videos of coaches and the editors per topic ---------------- */

	const VW_TONES = { samenspelen: '#2b2148', verdedigen: '#0f3550', transitie: '#3b2a12', passen: '#163a3a', schieten: '#173a2e', eentegeneen: '#3a1f24', dribbelen: '#24304a', afwerken: '#3a2a3a', rebounden: '#26361e', voetenwerk: '#33302a', balvaardigheid: '#2a3340', bewegen: '#1f3a33', teamafspraken: '#3a1f24', overig: '#2a2f36' };
	const vwTime = (s) => { s = Math.max(0, +s || 0); const m = Math.floor(s / 60), r = s % 60; return (m >= 60 ? Math.floor(m / 60) + ':' + String(m % 60).padStart(2, '0') : m) + ':' + String(r).padStart(2, '0'); };
	/** The court drawing behind a video that has not started yet: nothing is loaded from YouTube or Vimeo before a click. */
	const vwCourt = (big) => h('svg', { viewBox: '0 0 320 180', preserveAspectRatio: 'xMidYMid slice', 'aria-hidden': 'true', className: 'obc-vw__court' },
		h('g', { fill: 'none', stroke: 'rgba(255,255,255,.17)', strokeWidth: 2 }, h('rect', { x: 10, y: 10, width: 300, height: 160 }), h('path', { d: 'M125 10v62h70V10' }), h('circle', { cx: 160, cy: 72, r: 34 }), h('path', { d: 'M55 10v34a105 105 0 0 0 210 0V10' })),
		big && h('g', null, h('circle', { cx: 160, cy: 125, r: 6, fill: '#fc6719' }), h('circle', { cx: 85, cy: 100, r: 6, fill: '#fc6719' }), h('circle', { cx: 235, cy: 100, r: 6, fill: '#fc6719' }), h('circle', { cx: 150, cy: 90, r: 5, fill: '#fff' }), h('circle', { cx: 115, cy: 65, r: 5, fill: '#fff' }), h('circle', { cx: 210, cy: 70, r: 5, fill: '#fff' })));
	const vwPlayIcon = (n) => h('span', { className: 'obc-vw__play', style: { width: n + 'px', height: n + 'px' } }, h('svg', { width: n * 0.42, height: n * 0.42, viewBox: '0 0 24 24', 'aria-hidden': 'true' }, h('path', { d: 'M8 5v14l11-7z', fill: 'currentColor' })));
	const vwWho = (v) => h('span', { className: 'obc-vw__who' }, h('span', { className: cx('obc-vw__role', v.by_tc && 'is-tc') }, v.by_tc ? __('Redactie', 'online-basketball-coach') : __('Coach', 'online-basketball-coach')), h('span', { className: 'obc-vw__name' }, v.author));

	/** The first two skills of a video, then "+n". */
	const vwSkillChips = (v) => v.skills.slice(0, 2).map((x) => h('span', { key: x.id || x.title, className: 'obc-vw__chip' }, x.title)).concat(v.skills.length > 2 ? [h('span', { key: 'more', className: 'obc-vw__chip', title: v.skills.slice(2).map((x) => x.title).join(', ') }, '+' + (v.skills.length - 2))] : []);

	/** Choose several skills: chips of the chosen ones, a search box and a list grouped by skill type. */
	function SkillMultiPick({ label, skills, value, onChange }) {
		const [q, setQ] = useState('');
		const term = q.trim().toLowerCase();
		const types = [];
		skills.forEach((s) => { if (value.indexOf(s.id) >= 0 || (term && s.title.toLowerCase().indexOf(term) < 0)) return; const k = s.type ? s.type.id : 0; let g = types.find((t) => t.k === k); if (!g) { g = { k, name: s.type ? s.type.name : __('Zonder categorie', 'online-basketball-coach'), items: [] }; types.push(g); } g.items.push(s); });
		const n = types.reduce((m, g) => m + g.items.length, 0);
		const toggle = (id) => onChange(value.indexOf(id) >= 0 ? value.filter((x) => x !== id) : value.concat([id]));
		return h('div', { className: 'obc-field' },
			h('span', { className: 'obc-field__label' }, label),
			value.length > 0 && h('div', { className: 'obc-exchips' }, value.map((id) => skills.find((s) => s.id === id)).filter(Boolean).map((s) => h('button', { key: s.id, type: 'button', className: 'obc-exchip', onClick: () => toggle(s.id), title: __('Weghalen', 'online-basketball-coach'), 'aria-label': sprintf(__('%s weghalen', 'online-basketball-coach'), s.title) },
				h('span', { className: 'obc-exchip__dot', style: { background: s.type ? s.type.color : 'var(--obc-line-2)' } }), s.title, ' ×'))),
			skills.length ? h('div', { className: 'obc-vw__skillpick' },
				h('input', { className: 'obc-input', type: 'search', value: q, placeholder: __('Lijst inperken: typ een deel van de naam', 'online-basketball-coach'), 'aria-label': __('Vaardigheden zoeken', 'online-basketball-coach'), onChange: (e) => setQ(e.target.value) }),
				h('select', { className: 'obc-input', value: '', onChange: (e) => { const id = +e.target.value; if (id) toggle(id); }, 'aria-label': __('Vaardigheid toevoegen', 'online-basketball-coach') },
					h('option', { value: '' }, term ? sprintf(__('+ Vaardigheid toevoegen (%d gevonden)', 'online-basketball-coach'), n) : __('+ Vaardigheid toevoegen', 'online-basketball-coach')),
					types.map((g) => h('optgroup', { key: g.k, label: g.name }, g.items.map((x) => h('option', { key: x.id, value: x.id }, x.title))))))
				: h('span', { className: 'obc-muted obc-small' }, __('De vaardighedenbibliotheek is nog leeg. Voeg vaardigheden toe onder Opleidingsplan.', 'online-basketball-coach')));
	}

	function VideoCard({ v, onOpen }) {
		return h('article', { className: 'obc-vw__card' },
			h('button', { type: 'button', className: 'obc-vw__thumb', style: { background: VW_TONES[v.topic] || VW_TONES.overig }, onClick: onOpen, 'aria-label': sprintf(__('Bekijk: %s', 'online-basketball-coach'), v.title) },
				vwCourt(false), vwPlayIcon(52), v.pinned && h('span', { className: 'obc-vw__pin' }, __('Uitgelicht', 'online-basketball-coach'))),
			h('div', { className: 'obc-vw__body' },
				h('button', { type: 'button', className: 'obc-vw__title', onClick: onOpen }, v.title),
				(v.skills.length > 0 || v.categories.length > 0) && h('div', { className: 'obc-vw__chips' }, vwSkillChips(v), v.categories.length > 0 && h('span', { className: 'obc-vw__chip' }, v.categories.map((c) => c.name).join(' · '))),
				h('div', { className: 'obc-vw__meta' }, vwWho(v), h('span', { className: 'obc-vw__count', 'aria-label': plural(v.comment_count, __('%d reactie', 'online-basketball-coach'), __('%d reacties', 'online-basketball-coach')) }, h('svg', { width: 15, height: 15, viewBox: '0 0 24 24', 'aria-hidden': 'true', fill: 'none', stroke: 'currentColor', strokeWidth: 2, strokeLinejoin: 'round' }, h('path', { d: 'M4 5h16v11H9l-5 4z' })), v.comment_count))));
	}

	function VideoWall({ ctx, openId }) {
		const [s, reload] = useLoad(() => api(ctx.base + '/videos'), [ctx.clubId]);
		const [topic, setTopic] = useState('');
		const [q, setQ] = useState('');
		const [age, setAge] = useState('');
		const [by, setBy] = useState('');
		const [skill, setSkill] = useState('');
		const [form, setForm] = useState(null);
		const [said, setSaid] = useState({ q: '', ids: [] });
		const go = (id) => { window.location.hash = '#/videos' + (id ? '/' + id : ''); };
		// Also what is said in the video: the transcripts are searched on the server.
		useEffect(() => {
			const t = q.trim();
			if (t.length < 2) return undefined;
			const timer = setTimeout(() => api(ctx.base + '/videos/zoek' + qs({ q: t })).then((r) => setSaid({ q: t, ids: r.ids || [] }), () => {}), 300);
			return () => clearTimeout(timer);
		}, [q, ctx.clubId]);
		const d = s.data;
		if (!d) return h(Page, { title: __('Video’s', 'online-basketball-coach') }, h(ErrorNote, { error: s.error }), !s.error && h(Loading));
		const term = q.trim().toLowerCase();
		const match = (v) => (!term || [v.title, v.author, v.summary || ''].concat(v.skills.map((x) => x.title)).join(' ').toLowerCase().indexOf(term) >= 0 || (said.q === q.trim() && said.ids.indexOf(v.id) >= 0))
			&& (!skill || v.skills.some((x) => String(x.id) === skill))
			&& (!age || v.categories.some((c) => String(c.id) === age))
			&& (!by || (by === 'tc' ? v.by_tc : by === 'trainers' ? !v.by_tc && !v.mine : v.mine));
		const found = d.items.filter(match);
		const pinned = found.filter((v) => v.pinned);
		const featured = !topic && pinned[0];
		const sections = d.topics.map((t) => ({ t, list: found.filter((v) => v.topic === t.key) })).filter((x) => x.list.length && (!topic || x.t.key === topic));
		const count = (key) => found.filter((v) => v.topic === key).length;
		// Only skills that have a video, grouped by skill type like elsewhere in the app.
		const used = {};
		d.items.forEach((v) => v.skills.forEach((x) => { used[x.id] = (used[x.id] || 0) + 1; }));
		const skillGroups = [];
		d.skills.filter((x) => used[x.id] || String(x.id) === skill).forEach((x) => { const k = x.type ? x.type.id : 0; let g = skillGroups.find((t) => t.k === k); if (!g) { g = { k, name: x.type ? x.type.name : __('Zonder categorie', 'online-basketball-coach'), items: [] }; skillGroups.push(g); } g.items.push(x); });
		return h(Page, {
			title: __('Video’s', 'online-basketball-coach'),
			actions: d.can_post && h(Btn, { kind: 'primary', onClick: () => setForm({}) }, '+ ' + __('Video plaatsen', 'online-basketball-coach')),
		},
			h('p', { className: 'obc-vw__lead' }, __('Video’s van coaches en de redactie, per onderwerp. Kijk hoe anderen het aanpakken, stel een vraag en zet een video direct in je training.', 'online-basketball-coach')),
			featured && h('section', { className: 'obc-vw__hero', 'aria-label': __('Uitgelicht door de redactie', 'online-basketball-coach') },
				h('button', { type: 'button', className: 'obc-vw__heroimg', style: { background: VW_TONES[featured.topic] || VW_TONES.overig }, onClick: () => go(featured.id), 'aria-label': sprintf(__('Bekijk: %s', 'online-basketball-coach'), featured.title) }, vwCourt(true), vwPlayIcon(76)),
				h('div', { className: 'obc-vw__herotext' },
					h('span', { className: 'obc-vw__flag' }, __('Uitgelicht door de redactie', 'online-basketball-coach')),
					h('h2', { className: 'obc-vw__herotitle' }, h('button', { type: 'button', onClick: () => go(featured.id) }, featured.title)),
					h('div', { className: 'obc-vw__chips' }, h('span', { className: 'obc-vw__chip is-topic' }, featured.topic_name), vwSkillChips(featured), featured.categories.length > 0 && h('span', { className: 'obc-vw__chip' }, featured.categories.map((c) => c.name).join(' · '))),
					h('div', { className: 'obc-vw__meta' }, vwWho(featured), h('span', { className: 'obc-muted' }, plural(featured.comment_count, __('%d reactie', 'online-basketball-coach'), __('%d reacties', 'online-basketball-coach')))))),
			h('div', { className: 'obc-vw__filters' },
				h('div', { className: 'obc-vw__row' },
					h(Field, { label: __('Zoeken', 'online-basketball-coach') }, h('input', { className: 'obc-input', type: 'search', value: q, placeholder: __('Titel, vaardigheid, coach of wat er gezegd wordt', 'online-basketball-coach'), onChange: (e) => setQ(e.target.value) })),
					skillGroups.length > 0 && h(Field, { label: __('Vaardigheid', 'online-basketball-coach') }, h('select', { className: 'obc-input', value: skill, onChange: (e) => setSkill(e.target.value) }, h('option', { value: '' }, __('Alle vaardigheden', 'online-basketball-coach')), skillGroups.map((g) => h('optgroup', { key: g.k, label: g.name }, g.items.map((x) => h('option', { key: x.id, value: x.id }, x.title + ' (' + (used[x.id] || 0) + ')')))))),
					h(Field, { label: __('Leeftijd', 'online-basketball-coach') }, h('select', { className: 'obc-input', value: age, onChange: (e) => setAge(e.target.value) }, h('option', { value: '' }, __('Alle leeftijden', 'online-basketball-coach')), d.categories.map((c) => h('option', { key: c.id, value: c.id }, c.name)))),
					h(Field, { label: __('Geplaatst door', 'online-basketball-coach') }, h('select', { className: 'obc-input', value: by, onChange: (e) => setBy(e.target.value) }, h('option', { value: '' }, __('Iedereen', 'online-basketball-coach')), h('option', { value: 'tc' }, __('De redactie', 'online-basketball-coach')), h('option', { value: 'trainers' }, __('Andere coaches', 'online-basketball-coach')), h('option', { value: 'mine' }, __('Mijzelf', 'online-basketball-coach'))))),
				h('div', { className: 'obc-vw__topics', role: 'group', 'aria-label': __('Onderwerp', 'online-basketball-coach') },
					h('button', { type: 'button', className: cx('obc-vw__topic', !topic && 'is-on'), 'aria-pressed': !topic, onClick: () => setTopic('') }, __('Alle onderwerpen', 'online-basketball-coach'), ' ', h('span', null, found.length)),
					d.topics.filter((t) => count(t.key) > 0 || topic === t.key).map((t) => h('button', { key: t.key, type: 'button', className: cx('obc-vw__topic', topic === t.key && 'is-on'), 'aria-pressed': topic === t.key, onClick: () => setTopic(topic === t.key ? '' : t.key) }, t.label, ' ', h('span', null, count(t.key)))))),
			!d.items.length ? h(Empty, null, d.can_post ? __('Nog geen video’s. Plaats de eerste met Video plaatsen.', 'online-basketball-coach') : __('Nog geen video’s.', 'online-basketball-coach'))
				: !sections.length ? h(Empty, null, __('Geen video’s gevonden.', 'online-basketball-coach'))
				: sections.map(({ t, list }) => h('section', { key: t.key, className: 'obc-vw__section' },
					h('h2', { className: 'obc-vw__sectitle' }, t.label, ' ', h('span', null, plural(list.length, __('%d video', 'online-basketball-coach'), __('%d video’s', 'online-basketball-coach')))),
					h('div', { className: 'obc-vw__grid' }, list.map((v) => h(VideoCard, { key: v.id, v, onOpen: () => go(v.id) }))))),
			openId && h(VideoView, { key: openId, ctx, id: openId, wall: d, onClose: () => go(null), onEdit: (item) => setForm(item), onChanged: reload }),
			form && h(VideoForm, { ctx, wall: d, item: form.id ? form : null, onClose: () => setForm(null), onSaved: (id) => { setForm(null); reload(); go(id); } }));
	}

	function VideoView({ ctx, id, wall, onClose, onEdit, onChanged }) {
		const [s, reload] = useLoad(() => api(ctx.base + '/videos/' + id), [id]);
		const [start, setStart] = useState(null);
		const [text, setText] = useState('');
		const [adding, setAdding] = useState(false);
		const [busy, setBusy] = useState(false);
		const [err, setErr] = useState(null);
		const [txq, setTxq] = useState('');
		const v = s.data && s.data.item;
		const act = (p) => { setBusy(true); setErr(null); return p.then(() => { reload(); onChanged(); }, setErr).finally(() => setBusy(false)); };
		if (!v) return h(Dialog, { title: __('Video', 'online-basketball-coach'), onClose }, h('div', { className: 'obc-dialog__body obc-dialog__body--single' }, h(ErrorNote, { error: s.error }), !s.error && h(Loading)));
		if (adding) return h(ExerciseToTraining, { ctx, item: v, onClose: () => setAdding(false), post: (tid, block, minutes, start) => api(ctx.base + '/videos/' + v.id + '/training', { method: 'POST', data: { training_id: tid, block, minutes, start } }) });
		const embed = videoEmbed(v.url);
		const src = embed && start != null ? embed + (embed.indexOf('?') >= 0 ? '&' : '?') + (v.provider === 'vimeo' ? 'autoplay=1#t=' + start + 's' : 'autoplay=1&start=' + start) : null;
		const more = wall.items.filter((x) => x.topic === v.topic && x.id !== v.id).slice(0, 3);
		return h(Dialog, {
			title: v.title, onClose,
			eyebrow: h('span', { className: 'obc-vw__chips' }, v.pinned && h('span', { className: 'obc-vw__flag' }, __('Uitgelicht door de redactie', 'online-basketball-coach')), h('span', { className: 'obc-vw__chip is-topic' }, v.topic_name), v.categories.length > 0 && h('span', { className: 'obc-vw__chip' }, v.categories.map((c) => c.name).join(' · '))),
			foot: h(Fragment, null,
				h(Btn, { kind: 'primary', onClick: () => setAdding(true) }, __('Toevoegen aan training', 'online-basketball-coach')),
				wall.can_pin && h(Btn, { disabled: busy, onClick: () => act(api(ctx.base + '/videos/' + v.id, { method: 'PATCH', data: { pinned: !v.pinned } })) }, v.pinned ? __('Niet meer uitlichten', 'online-basketball-coach') : __('Uitlichten', 'online-basketball-coach')),
				h('span', { style: { flex: 1 } }),
				v.can_edit && h(Btn, { kind: 'ghost', onClick: () => onEdit(v) }, __('Bewerken', 'online-basketball-coach')),
				v.can_edit && h(Btn, { kind: 'ghost', disabled: busy, onClick: () => window.confirm(__('Deze video verwijderen? De reacties gaan ook weg.', 'online-basketball-coach')) && api(ctx.base + '/videos/' + v.id, { method: 'DELETE' }).then(() => { onChanged(); onClose(); }, setErr) }, __('Verwijderen', 'online-basketball-coach')),
				h(Btn, { onClick: onClose }, __('Sluiten', 'online-basketball-coach'))),
		},
			h('div', { className: 'obc-dialog__body obc-vw__view' },
				h('div', { className: 'obc-vw__main' },
					h(ErrorNote, { error: err }),
					h('div', { className: 'obc-vw__player', style: { background: VW_TONES[v.topic] || VW_TONES.overig } },
						src ? h('iframe', { src, title: v.title, allow: 'autoplay; encrypted-media; picture-in-picture; fullscreen', allowFullScreen: true })
							: embed ? h('button', { type: 'button', className: 'obc-vw__start', onClick: () => setStart(0), 'aria-label': __('Video afspelen', 'online-basketball-coach') }, vwCourt(true), vwPlayIcon(84))
							: h('a', { className: 'obc-vw__start', href: v.url, target: '_blank', rel: 'noopener noreferrer' }, vwCourt(true), vwPlayIcon(84))),
					h('div', { className: 'obc-vw__meta' }, vwWho(v), h('span', { className: 'obc-muted obc-small' }, trDate(v.created_at.slice(0, 10)) + ' · ' + (v.visibility === 'mine' ? __('alleen jij', 'online-basketball-coach') : __('alle coaches', 'online-basketball-coach')))),
					(v.notes || v.chapters.length > 0) && h('section', { className: 'obc-vw__box' },
						h('h3', null, __('Waar let je op', 'online-basketball-coach')),
						v.notes && h('div', { className: 'obc-wiki obc-vw__notes', dangerouslySetInnerHTML: { __html: richHtml(v.notes) } }),
						v.chapters.length > 0 && h('ol', { className: 'obc-vw__chapters' }, v.chapters.map((c, i) => h('li', { key: i }, h('button', { type: 'button', disabled: !embed, onClick: () => setStart(c.at) }, h('strong', null, vwTime(c.at)), ' ', c.label))))),
					(v.summary || (v.can_edit && v.transcript && wall.ai)) && h('section', { className: 'obc-vw__box' },
						h('h3', null, __('Samenvatting', 'online-basketball-coach')),
						v.summary && h('div', { className: 'obc-vw__summary' }, vwSummary(v.summary)),
						v.can_edit && v.transcript && wall.ai && h('div', null, h(Btn, { size: 'sm', disabled: busy, onClick: () => (!v.summary || window.confirm(__('De huidige samenvatting vervangen door een nieuwe van Claude?', 'online-basketball-coach'))) && act(api(ctx.base + '/videos/' + v.id + '/samenvatting', { method: 'POST' })) }, busy ? __('Bezig…', 'online-basketball-coach') : v.summary ? __('Opnieuw laten samenvatten', 'online-basketball-coach') : __('Samenvatting maken', 'online-basketball-coach')),
							h('span', { className: 'obc-muted obc-small', style: { marginLeft: '8px' } }, __('Claude vat het transcript samen; lees het na en pas het zo nodig aan via Bewerken.', 'online-basketball-coach')))),
					v.transcript && h('details', { className: 'obc-vw__box obc-vw__tx' },
						h('summary', null, h('strong', null, __('Transcript', 'online-basketball-coach')), ' ', h('span', { className: 'obc-muted obc-small' }, embed && vwTxLines(v.transcript).some((l) => l.at != null) ? __('klik op een tijd om vanaf daar te kijken', 'online-basketball-coach') : '')),
						h('input', { className: 'obc-input obc-input--sm', type: 'search', value: txq, placeholder: __('Zoeken in het transcript', 'online-basketball-coach'), 'aria-label': __('Zoeken in het transcript', 'online-basketball-coach'), onChange: (e) => setTxq(e.target.value) }),
						h('div', { className: 'obc-vw__txlines' }, vwTxLines(v.transcript).filter((l) => !txq.trim() || l.text.toLowerCase().indexOf(txq.trim().toLowerCase()) >= 0).map((l, i) => h('p', { key: i },
							l.at != null && h('button', { type: 'button', className: 'obc-vw__txat', disabled: !embed, onClick: () => setStart(l.at) }, vwTime(l.at)), ' ', l.text)))),
					h('section', { className: 'obc-vw__box' },
						h('h3', null, __('Vragen en reacties', 'online-basketball-coach'), ' ', h('span', { className: 'obc-muted' }, v.comments.length)),
						v.comments.map((c) => h('div', { key: c.id, className: 'obc-vw__comment' },
							h('span', { className: cx('obc-vw__avatar', c.is_tc && 'is-tc') }, c.is_tc ? __('OBC', 'online-basketball-coach') : (c.author || '?').split(/\s+/).map((x) => x[0]).join('').slice(0, 2).toUpperCase()),
							h('div', null, h('div', { className: 'obc-small' }, h('strong', null, c.author), ' ', h('span', { className: 'obc-muted' }, '· ' + trDate(c.at.slice(0, 10))), c.can_edit && h('button', { type: 'button', className: 'obc-linkbtn obc-small', style: { marginLeft: '8px' }, onClick: () => window.confirm(__('Deze reactie verwijderen?', 'online-basketball-coach')) && act(api(ctx.base + '/videos/' + v.id + '/comments/' + c.id, { method: 'DELETE' })) }, __('Verwijderen', 'online-basketball-coach'))), h('p', null, c.body)))),
						h(Field, { label: __('Jouw vraag of reactie', 'online-basketball-coach') }, h('textarea', { className: 'obc-input', rows: 3, value: text, placeholder: __('Bijvoorbeeld: hoe pak jij dit aan bij een jonger team?', 'online-basketball-coach'), onChange: (e) => setText(e.target.value) })),
						h('div', null, h(Btn, { kind: 'primary', disabled: busy || !text.trim(), onClick: () => act(api(ctx.base + '/videos/' + v.id + '/comments', { method: 'POST', data: { body: text } })).then(() => setText('')) }, __('Plaatsen', 'online-basketball-coach'))))),
				h('aside', { className: 'obc-vw__side' },
					v.skills.length > 0 && h('section', { className: 'obc-vw__box' }, h('h3', null, __('Hoort bij', 'online-basketball-coach')), v.skills.map((x) => h('div', { key: x.id || x.title, className: 'obc-vw__link' }, h('span', null, __('Vaardigheid', 'online-basketball-coach')), h('strong', null, x.title)))),
					more.length > 0 && h('section', { className: 'obc-vw__box' }, h('h3', null, sprintf(__('Meer over %s', 'online-basketball-coach'), v.topic_name.toLowerCase())),
						more.map((x) => h('a', { key: x.id, className: 'obc-vw__mini', href: '#/videos/' + x.id }, h('span', { className: 'obc-vw__minithumb', style: { background: VW_TONES[x.topic] || VW_TONES.overig } }, vwPlayIcon(22)), h('span', null, h('strong', null, x.title), h('span', { className: 'obc-muted obc-small' }, x.author))))))));
	}

	/** Transcript lines: "2:31 tekst" gets its time in seconds (at), other lines are plain text. */
	function vwTxLines(tx) {
		return String(tx || '').split('\n').filter((l) => l.trim()).map((l) => {
			const m = l.match(/^(?:(\d{1,2}):)?(\d{1,2}):(\d{2})\s+(.*)$/);
			return m ? { at: (+(m[1] || 0)) * 3600 + (+m[2]) * 60 + (+m[3]), text: m[4] } : { at: null, text: l };
		});
	}

	/** A summary: html from the editor or Claude; older plain text: lines, "- " lines as a list. */
	function vwSummary(text) {
		if (/<[a-z][\s\S]*>/i.test(String(text))) return h('div', { className: 'obc-wiki', dangerouslySetInnerHTML: { __html: text } });
		const out = [];
		let list = null;
		String(text).split('\n').forEach((l, i) => {
			const m = l.match(/^\s*[-•*]\s+(.*)$/);
			if (m) { if (!list) { list = []; out.push(h('ul', { key: 'u' + i }, list)); } list.push(h('li', { key: i }, m[1])); }
			else if (l.trim()) { list = null; out.push(h('p', { key: i }, l)); }
		});
		return out;
	}

	/** An older plain-text summary as html for the editor ("- " lines become a list). */
	function vwSumHtml(text) {
		const t = String(text || '');
		if (!t || /<[a-z][\s\S]*>/i.test(t)) return t;
		let out = '', list = false;
		t.split('\n').forEach((l) => {
			const m = l.match(/^\s*[-•*]\s+(.*)$/);
			if (m) { if (!list) { out += '<ul>'; list = true; } out += '<li>' + escHtml(m[1]) + '</li>'; return; }
			if (list) { out += '</ul>'; list = false; }
			if (l.trim()) out += '<p>' + escHtml(l) + '</p>';
		});
		return out + (list ? '</ul>' : '');
	}

	function VideoForm({ ctx, wall, item, onClose, onSaved }) {
		const [f, bind, setF] = useForm(item ? { url: item.url, title: item.title, topic: item.topic, skill_ids: (item.skills || []).map((x) => x.id), category_ids: item.categories.map((c) => c.id), notes: item.notes || '', chapters: (item.chapters || []).map((c) => ({ at: vwTime(c.at), label: c.label })), visibility: item.visibility, pinned: item.pinned, transcript: item.transcript || '', summary: item.summary || '' } : { url: '', title: '', topic: 'verdedigen', skill_ids: [], category_ids: [], notes: '', chapters: [], visibility: 'all', pinned: false, transcript: '', summary: '' });
		const readTx = (e) => { const file = e.target.files && e.target.files[0]; if (!file) return; const r = new FileReader(); r.onload = () => setF((o) => Object.assign({}, o, { transcript: String(r.result || '') })); r.readAsText(file); e.target.value = ''; };
		const toggleAge = (id) => setF((o) => Object.assign({}, o, { category_ids: o.category_ids.indexOf(id) >= 0 ? o.category_ids.filter((x) => x !== id) : o.category_ids.concat([id]) }));
		const setCh = (i, k, val) => setF((o) => Object.assign({}, o, { chapters: o.chapters.map((c, j) => (j === i ? Object.assign({}, c, { [k]: val }) : c)) }));
		const ok = videoEmbed(f.url.trim());
		const [submit, busy, error] = useSubmit(() => {
			const data = Object.assign({}, f, { url: f.url.trim(), chapters: f.chapters.filter((c) => c.label.trim()) });
			if (!wall.can_pin) delete data.pinned;
			return item ? api(ctx.base + '/videos/' + item.id, { method: 'PATCH', data }) : api(ctx.base + '/videos', { method: 'POST', data });
		}, (r) => onSaved(item ? item.id : r.item_id));
		const vis = wall.is_central ? [] : [['all', __('Alle coaches', 'online-basketball-coach'), __('Hij staat bij de video’s van alle coaches, met jouw naam erbij.', 'online-basketball-coach')], ['mine', __('Alleen ik', 'online-basketball-coach'), __('Handig voor beelden van je eigen team of als geheugensteun.', 'online-basketball-coach')]];
		return h(Dialog, { title: item ? __('Video bewerken', 'online-basketball-coach') : __('Video plaatsen', 'online-basketball-coach'), onClose,
			foot: h(Fragment, null, h('span', { style: { flex: 1 } }), h(Btn, { kind: 'ghost', onClick: onClose }, __('Sluiten', 'online-basketball-coach')), h(Btn, { kind: 'primary', disabled: busy || !f.title.trim() || !ok, onClick: submit }, busy ? __('Bezig…', 'online-basketball-coach') : item ? __('Opslaan', 'online-basketball-coach') : __('Plaatsen', 'online-basketball-coach'))) },
			h('div', { className: 'obc-dialog__body obc-dialog__body--single obc-vw__form' },
				h(ErrorNote, { error }),
				h(Field, { label: __('Link van de video', 'online-basketball-coach') }, h('input', Object.assign({ className: 'obc-input', type: 'url', placeholder: 'https://youtu.be/…' }, bind('url'))),
					h('span', { className: 'obc-muted obc-small' }, f.url.trim() && !ok ? __('Plak een link van YouTube of Vimeo.', 'online-basketball-coach') : __('Zet een video op YouTube of Vimeo op niet openbaar, dan zien alleen mensen met de link hem.', 'online-basketball-coach'))),
				h(Field, { label: __('Titel', 'online-basketball-coach') }, h('input', Object.assign({ className: 'obc-input', maxLength: 160 }, bind('title')))),
				h(Field, { label: __('Onderwerp', 'online-basketball-coach') }, h('select', Object.assign({ className: 'obc-input' }, bind('topic')), wall.topics.map((t) => h('option', { key: t.key, value: t.key }, t.label)))),
				h(SkillMultiPick, { label: __('Vaardigheden (een of meer)', 'online-basketball-coach'), skills: wall.skills, value: f.skill_ids, onChange: (ids) => setF((o) => Object.assign({}, o, { skill_ids: ids })) }),
				h('div', { className: 'obc-field' }, h('span', { className: 'obc-field__label' }, __('Voor welke leeftijden', 'online-basketball-coach')),
					h('div', { className: 'obc-vw__ages' }, wall.categories.map((c) => h('button', { key: c.id, type: 'button', className: cx('obc-exage', f.category_ids.indexOf(c.id) >= 0 && 'is-on'), 'aria-pressed': f.category_ids.indexOf(c.id) >= 0, onClick: () => toggleAge(c.id) }, c.name)))),
				h(RichField, { label: __('Waar let je op', 'online-basketball-coach'), value: f.notes, placeholder: __('Kort: wat zie je, en waarom laat je dit zien?', 'online-basketball-coach'), onChange: (html) => setF((o) => Object.assign({}, o, { notes: html })) }),
				h('div', { className: 'obc-field' }, h('span', { className: 'obc-field__label' }, __('Hoofdstukken (optioneel)', 'online-basketball-coach')),
					f.chapters.map((c, i) => h('div', { key: i, className: 'obc-vw__chrow' },
						h('input', { className: 'obc-input', value: c.at, placeholder: '2:30', 'aria-label': __('Tijd', 'online-basketball-coach'), onChange: (e) => setCh(i, 'at', e.target.value) }),
						h('input', { className: 'obc-input', value: c.label, placeholder: __('Wat er dan te zien is', 'online-basketball-coach'), 'aria-label': __('Omschrijving', 'online-basketball-coach'), onChange: (e) => setCh(i, 'label', e.target.value) }),
						h(Btn, { kind: 'ghost', size: 'sm', onClick: () => setF((o) => Object.assign({}, o, { chapters: o.chapters.filter((x, j) => j !== i) })), 'aria-label': __('Hoofdstuk weghalen', 'online-basketball-coach') }, '×'))),
					f.chapters.length < 12 && h('div', null, h(Btn, { size: 'sm', onClick: () => setF((o) => Object.assign({}, o, { chapters: o.chapters.concat([{ at: '', label: '' }]) })) }, '+ ' + __('Hoofdstuk', 'online-basketball-coach')))),
				h(Field, { label: __('Transcript (optioneel)', 'online-basketball-coach') },
					h('textarea', Object.assign({ className: 'obc-input', rows: 5, placeholder: __('Plak de tekst van de video, of kies een ondertitelbestand. Bij YouTube: … onder de video → Transcript weergeven, en kopieer de tekst.', 'online-basketball-coach') }, bind('transcript'))),
					h('span', { className: 'obc-vw__txfile' }, h('label', { className: 'obc-btn obc-btn--secondary obc-btn--sm' }, __('Bestand kiezen (.srt, .vtt of .txt)', 'online-basketball-coach'), h('input', { type: 'file', accept: '.srt,.vtt,.txt,text/plain,text/vtt', hidden: true, onChange: readTx })),
						h('span', { className: 'obc-muted obc-small' }, __('Met tijden erin kun je straks op een tijd klikken om vanaf daar te kijken.', 'online-basketball-coach')))),
				h(RichField, { label: __('Samenvatting (optioneel)', 'online-basketball-coach'), value: vwSumHtml(f.summary), placeholder: __('Waar gaat de video over, en wat neem je mee naar de training?', 'online-basketball-coach'), onChange: (v) => setF((o) => Object.assign({}, o, { summary: v })) }),
				wall.ai && h('p', { className: 'obc-muted obc-small', style: { marginTop: '-8px' } }, __('Of laat Claude hem maken: sla eerst op met een transcript en kies dan bij de video Samenvatting maken.', 'online-basketball-coach')),
				vis.length > 0 && h('fieldset', { className: 'obc-vw__vis' }, h('legend', { className: 'obc-field__label' }, __('Wie mag hem zien', 'online-basketball-coach')),
					vis.map(([k, label, hint]) => h('label', { key: k, className: cx('obc-vw__visopt', f.visibility === k && 'is-on') }, h('input', { type: 'radio', name: 'obc-vw-vis', checked: f.visibility === k, onChange: () => setF((o) => Object.assign({}, o, { visibility: k })) }), h('span', null, h('strong', null, label), h('span', { className: 'obc-muted obc-small' }, hint))))),
				wall.can_pin && h(Check, { label: __('Uitlichten: groot bovenaan bij de video’s van alle coaches', 'online-basketball-coach'), checked: !!f.pinned, onChange: (val) => setF((o) => Object.assign({}, o, { pinned: val })) })));
	}

	/** From an exercise (or a video, with post): add it to a block of a coming training, one of your templates, or a new training. */
	function ExerciseToTraining({ ctx, item, onClose, post }) {
		const [s] = useLoad(() => api(ctx.base + '/trainings' + qs({ season_id: ctx.seasonId || '' })), [ctx.clubId, ctx.seasonId]);
		const [target, setTarget] = useState('');
		const [nw, setNw] = useState(null);
		const [block, setBlock] = useState(null);
		const [minutes, setMinutes] = useState('');
		const [from, setFrom] = useState('');
		const [done, setDone] = useState(null);
		const tid = /^\d+$/.test(target) ? +target : 0;
		const [t] = useLoad(() => (tid ? api(ctx.base + '/trainings/' + tid) : Promise.resolve(null)), [tid]);
		const d = s.data;
		const mine = d ? d.teams.filter((x) => x.mine) : [];
		const coming = d ? d.items.filter((x) => x.can_edit && x.status === 'planned' && x.date >= d.today) : [];
		const tpls = d ? d.templates : [];
		useEffect(() => {
			if (!d || target) return;
			const t0 = mine[0];
			if (t0) setNw({ team: t0.id, date: (t0.next[0] && t0.next[0].date) || d.today });
			setTarget(coming[0] ? String(coming[0].id) : mine.length ? 'new' : tpls[0] ? String(tpls[0].id) : '');
		}, [d]);
		const label = (x) => (x.template ? x.title : trCap(trDate(x.date)) + (x.team ? ' · ' + x.team.name : '') + (x.title ? ' · ' + x.title : ''));
		const cur = tid && t.data && t.data.item && t.data.item.id === tid ? t.data.item : null;
		const names = target === 'new' ? (d ? d.blocks : []) : cur ? cur.blocks.map((b) => b.name) : [];
		const blk = block != null && block < names.length ? block : names.length > 1 ? 1 : 0;
		const already = !post && cur && cur.blocks.some((b) => (b.items || []).some((x) => x.exercise_id === item.id));
		const add = (id) => (post ? post(id, blk, +minutes || 0, from.trim()) : api(ctx.base + '/trainings/' + id + '/exercises', { method: 'POST', data: { exercise_id: item.id, block: blk, minutes: +minutes || 0 } }));
		const [submit, busy, error] = useSubmit(() => (target === 'new' ? api(ctx.base + '/trainings', { method: 'POST', data: { team_id: +nw.team, date: nw.date } }).then((r) => add(r.item_id)) : add(tid)), (r) => setDone(r));
		if (done) {
			const x = done.item;
			return h(Dialog, { title: __('Toegevoegd aan training', 'online-basketball-coach'), narrow: true, onClose,
				foot: h(Fragment, null, h('span', { style: { flex: 1 } }), h(Btn, { kind: 'ghost', onClick: onClose }, __('Sluiten', 'online-basketball-coach')), h('a', { className: 'obc-btn obc-btn--primary', href: '#/trainingen/' + x.id }, __('Training openen', 'online-basketball-coach'))) },
				h('div', { className: 'obc-dialog__body obc-dialog__body--single' }, h('p', { style: { margin: 0 } }, sprintf(__('"%1$s" staat nu in %2$s, blok %3$s.', 'online-basketball-coach'), item.title, label(x), (x.blocks[done.block] || {}).name || ''))));
		}
		const ready = d && target && (target === 'new' ? nw && nw.team && nw.date : cur) && names.length > 0;
		return h(Dialog, { title: __('Aan training toevoegen', 'online-basketball-coach'), eyebrow: h('span', { className: 'obc-muted obc-small' }, item.title), narrow: true, onClose,
			foot: h(Fragment, null, h('span', { style: { flex: 1 } }), h(Btn, { kind: 'ghost', onClick: onClose }, __('Annuleren', 'online-basketball-coach')), h(Btn, { kind: 'primary', disabled: busy || !ready, onClick: submit }, busy ? __('Bezig…', 'online-basketball-coach') : __('Toevoegen', 'online-basketball-coach'))) },
			h('div', { className: 'obc-dialog__body obc-dialog__body--single' },
				h('div', { style: { display: 'flex', flexDirection: 'column', gap: '14px' } },
					h(ErrorNote, { error: error || s.error }),
					!d ? (!s.error && h(Loading))
						: !coming.length && !tpls.length && !mine.length ? h('p', { className: 'obc-muted', style: { margin: 0 } }, (post ? __('Je traint in dit seizoen geen team en hebt geen eigen sjablonen, dus er is geen training om de video aan toe te voegen.', 'online-basketball-coach') : __('Je traint in dit seizoen geen team en hebt geen eigen sjablonen, dus er is geen training om de oefening aan toe te voegen.', 'online-basketball-coach')))
						: h(Fragment, null,
							h(Field, { label: __('Training', 'online-basketball-coach') }, h('select', { className: 'obc-input', value: target, onChange: (e) => { setTarget(e.target.value); setBlock(null); } },
								coming.length > 0 && h('optgroup', { label: __('Komende trainingen', 'online-basketball-coach') }, coming.map((x) => h('option', { key: x.id, value: x.id }, label(x)))),
								tpls.length > 0 && h('optgroup', { label: __('Mijn sjablonen', 'online-basketball-coach') }, tpls.map((x) => h('option', { key: x.id, value: x.id }, x.title))),
								mine.length > 0 && h('option', { value: 'new' }, __('Nieuwe training…', 'online-basketball-coach')))),
							target === 'new' && nw && h('div', { style: { display: 'grid', gridTemplateColumns: 'minmax(0, 1fr) minmax(0, 1fr)', gap: '10px' } },
								h(Field, { label: __('Team', 'online-basketball-coach') }, h('select', { className: 'obc-input', value: nw.team, onChange: (e) => { const x = mine.find((m) => m.id === +e.target.value); setNw({ team: +e.target.value, date: (x && x.next[0] && x.next[0].date) || d.today }); } }, mine.map((m) => h('option', { key: m.id, value: m.id }, m.name)))),
								h(Field, { label: __('Datum', 'online-basketball-coach') }, h('input', { className: 'obc-input', type: 'date', value: nw.date, onChange: (e) => setNw(Object.assign({}, nw, { date: e.target.value })) }))),
							tid > 0 && !cur && !t.error && h(Loading),
							h(ErrorNote, { error: t.error }),
							names.length > 0 && h('div', { style: { display: 'grid', gridTemplateColumns: 'minmax(0, 2fr) minmax(0, 1fr)', gap: '10px' } },
								h(Field, { label: __('Blok', 'online-basketball-coach') }, h('select', { className: 'obc-input', value: blk, onChange: (e) => setBlock(+e.target.value) }, names.map((n, i) => h('option', { key: i, value: i }, n)))),
								h(Field, { label: __('Minuten (optioneel)', 'online-basketball-coach') }, h('input', { className: 'obc-input', type: 'number', min: 0, max: 240, value: minutes, onChange: (e) => setMinutes(e.target.value) }))),
							post && h(Field, { label: __('Bekijken vanaf (optioneel)', 'online-basketball-coach') },
								h('input', { className: 'obc-input', value: from, placeholder: __('Bijvoorbeeld 2:30', 'online-basketball-coach'), inputMode: 'numeric', style: { maxWidth: '160px' }, onChange: (e) => setFrom(e.target.value) }),
								(item.chapters || []).length > 0 && h('span', { className: 'obc-vw__chips', style: { marginTop: '6px' } }, item.chapters.map((c, i) => h('button', { key: i, type: 'button', className: cx('obc-exage', from === vwTime(c.at) && 'is-on'), onClick: () => setFrom(vwTime(c.at)) }, vwTime(c.at) + ' ' + c.label))),
								h('span', { className: 'obc-muted obc-small' }, __('Minuten en seconden. De link in de training start de video op dat moment.', 'online-basketball-coach'))),
							already && h('span', { className: 'obc-muted obc-small' }, __('Deze oefening staat al in deze training. Je voegt hem nog een keer toe.', 'online-basketball-coach')),
							h('span', { className: 'obc-muted obc-small' }, (post ? __('De video komt onderaan het blok, met de link en waar je op let. Volgorde, minuten en notities pas je aan in de training.', 'online-basketball-coach') : __('De oefening komt onderaan het blok. Volgorde, minuten en notities pas je aan in de training.', 'online-basketball-coach')))))));
	}

	/** Plain text with its https links clickable (a video in a training). */
	const plainLinks = (text) => String(text || '').split(/(https:\/\/[^\s<>"]+)/).map((p, i) => (i % 2 ? h('a', { key: i, href: p, target: '_blank', rel: 'noopener noreferrer' }, p) : p));

	/* ---------------- trainings: blocks with exercises from the bank, print, copy, templates, ticking off ---------------- */

	const TR_NEW = 'obc_new_training';
	const trDate = (d, long) => (d ? new Date(d + 'T12:00:00').toLocaleDateString(LOCALE, long ? { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' } : { weekday: 'short', day: 'numeric', month: 'short' }) : '');
	const trTime = (t) => (t.start_time ? t.start_time + (t.end_time ? '–' + t.end_time : '') : '');
	const trSpan = (a, b) => { if (!a || !b) return 0; const m = (x) => +x.slice(0, 2) * 60 + +x.slice(3, 5); return m(b) - m(a); };
	const trCap = (s) => (s ? s.charAt(0).toUpperCase() + s.slice(1) : s);
	let trSeq = 0;
	const trK = () => 'k' + (++trSeq);
	/** Divides total over parts in proportion (parts without minutes stay 0); whole fives when possible. Same as the server. */
	const trSpread = (mins, total) => {
		const sum = mins.reduce((a, b) => a + b, 0);
		if (sum <= 0 || total <= 0) return mins;
		const unit = total % 5 === 0 && !mins.some((m) => m > 0 && m < 5) ? 5 : 1;
		const out = mins.map((m) => (m > 0 ? Math.max(1, Math.floor(m * total / sum / unit)) * unit : 0));
		const rest = mins.map((m) => (m > 0 ? m * total / sum / unit - Math.floor(m * total / sum / unit) : -1));
		let left = Math.round((total - out.reduce((a, b) => a + b, 0)) / unit);
		const keys = rest.map((r, i) => [r, i]).filter((x) => x[0] >= 0).sort((a, b) => b[0] - a[0] || a[1] - b[1]).map((x) => x[1]);
		for (let n = 0; left > 0 && keys.length; n++, left--) out[keys[n % keys.length]] += unit;
		while (left < 0) { const big = out.indexOf(Math.max.apply(null, out)); out[big] -= unit; left++; }
		return out;
	};
	const trLen = (b) => +b.minutes || b.items.reduce((n, it) => n + (+it.minutes || 0), 0);
	/** Blocks and their parts scaled to a training of span minutes, e.g. 75 instead of 90. */
	const trFit = (blocks, span) => {
		const lens = blocks.map(trLen);
		const sum = lens.reduce((a, b) => a + b, 0);
		if (span <= 0 || sum <= 0 || sum === span) return blocks;
		const nw = trSpread(lens, span);
		return blocks.map((b, i) => {
			const im = b.items.map((it) => +it.minutes || 0);
			const isum = im.reduce((a, c) => a + c, 0);
			let items = b.items;
			if (isum > 0) {
				const target = isum >= lens[i] ? nw[i] : Math.round(isum * nw[i] / Math.max(1, lens[i]));
				const m = trSpread(im, target);
				items = b.items.map((it, k) => (im[k] > 0 ? Object.assign({}, it, { minutes: m[k] }) : it));
			}
			return Object.assign({}, b, { items }, +b.minutes > 0 ? { minutes: nw[i] } : {});
		});
	};
	const trPrep = (blocks) => blocks.map((b) => Object.assign({}, b, { _k: trK(), items: (b.items || []).map((it) => Object.assign({}, it, { _k: trK() })) }));
	const trClean = (blocks) => blocks.map((b) => ({ name: b.name, minutes: +b.minutes || 0, items: b.items.map((it) => (it.exercise_id
		? { exercise_id: it.exercise_id, note: it.note || '', minutes: +it.minutes || 0 }
		: { title: it.title, text: it.text || '', note: it.note || '', minutes: +it.minutes || 0, diagrams: it.diagrams || [] })) }));
	const trMove = (list, i, n) => { const j = i + n; if (j < 0 || j >= list.length) return list; const c = list.slice(); const x = c.splice(i, 1)[0]; c.splice(j, 0, x); return c; };
	const trNum = (value, onChange, label) => h('input', { className: 'obc-input', type: 'number', min: 0, max: 240, value: value || '', placeholder: '0', onChange: (e) => onChange(e.target.value), 'aria-label': label, style: { width: '64px', textAlign: 'right' } });
	const trStatus = (t) => (t.status === 'given' ? h(Badge, { tone: 'ok' }, __('Gegeven', 'online-basketball-coach')) : null);
	const trSkillIds = (blocks, exd) => { const out = []; if (!exd) return out; blocks.forEach((b) => b.items.forEach((it) => { const x = it.exercise_id && exd.items.find((e) => e.id === it.exercise_id); if (x) x.skill_ids.forEach((id) => { if (out.indexOf(id) < 0) out.push(id); }); })); return out; };

	function TrainingRows({ items, empty }) {
		if (!items.length) return h('div', { className: 'obc-card__body' }, h(Empty, null, empty));
		return h('ul', { className: 'obc-list obc-evlist' }, items.map((t) => h('li', { key: t.id, className: 'obc-list__row' },
			h('span', { className: 'obc-evlist__main' },
				h('a', { href: '#/trainingen/' + t.id, className: 'obc-strong-link' }, t.template ? t.title : trCap(trDate(t.date)) + (t.title ? ' · ' + t.title : '')),
				h('span', { className: 'obc-muted obc-small' }, [!t.template && t.team && t.team.name, !t.template && trTime(t), !t.template && t.location && t.location.name, t.minutes > 0 && sprintf(__('%d min', 'online-basketball-coach'), t.minutes), plural(t.exercises, __('%d onderdeel', 'online-basketball-coach'), __('%d onderdelen', 'online-basketball-coach'))].filter(Boolean).join(' · '))),
			trStatus(t))));
	}

	/** New training: team, date (from the training schedule) and the start: default blocks or a template. */
	function TrainingNew({ ctx, teams, templates, locations = [], init, onClose }) {
		const mine = teams.filter((t) => t.mine);
		const t0 = mine.find((t) => t.id === (init && init.team)) || mine[0];
		const pickSlot = (t, week) => { const list = (t && t.next) || []; if (week) { const end = spAdd(week, 6); return list.find((x) => x.date >= week && x.date <= end) || { date: week, start_time: '', end_time: '' }; } return list[0] || { date: '', start_time: '', end_time: '' }; };
		const s0 = init && init.date ? Object.assign({ start_time: '', end_time: '' }, ((t0 && t0.next) || []).find((x) => x.date === init.date) || {}, { date: init.date }) : pickSlot(t0, init && init.week);
		const [f, setF] = useState({ team: t0 ? t0.id : '', date: s0.date, start_time: s0.start_time || '', end_time: s0.end_time || '', location: s0.location_id ? String(s0.location_id) : '', from: (init && init.blocks) ? 'example' : ((init && init.from) || '') });
		const team = mine.find((t) => t.id === +f.team);
		const set = (patch) => setF(Object.assign({}, f, patch));
		const [submit, busy, error] = useSubmit(() => api(ctx.base + '/trainings', { method: 'POST', data: { team_id: +f.team, date: f.date, start_time: f.start_time, end_time: f.end_time, location_id: f.location ? +f.location : 0, from_id: f.from && f.from !== 'example' ? f.from : undefined, blocks: f.from === 'example' ? init.blocks : undefined, title: f.from === 'example' ? init.title : undefined } }), (r) => go('trainingen/' + r.item_id));
		return h(Dialog, { title: __('Nieuwe training', 'online-basketball-coach'), narrow: true, onClose,
			foot: h(Fragment, null, h('span', { style: { flex: 1 } }), h(Btn, { kind: 'ghost', onClick: onClose }, __('Annuleren', 'online-basketball-coach')), h(Btn, { kind: 'primary', disabled: busy || !f.team || !f.date, onClick: submit }, busy ? __('Bezig…', 'online-basketball-coach') : __('Training maken', 'online-basketball-coach'))) },
			h('div', { className: 'obc-dialog__body obc-dialog__body--single' },
				!mine.length ? h(Empty, null, __('Je bent in dit seizoen nog niet als trainer aan een team gekoppeld.', 'online-basketball-coach')) : h('div', { className: 'obc-stack' },
					h(ErrorNote, { error }),
					h(Field, { label: __('Team', 'online-basketball-coach') }, h('select', { className: 'obc-input', value: f.team, onChange: (e) => { const t = mine.find((x) => x.id === +e.target.value); const sl = pickSlot(t); set({ team: e.target.value, date: sl.date, start_time: sl.start_time, end_time: sl.end_time, location: sl.location_id ? String(sl.location_id) : '' }); } }, mine.map((t) => h('option', { key: t.id, value: t.id }, t.name + (t.category ? ' · ' + t.category : ''))))),
					team && team.next.length > 0 && h('div', { style: { display: 'flex', flexDirection: 'column', gap: '6px' } },
						h('span', { className: 'obc-field__label' }, __('Volgende trainingen volgens het rooster', 'online-basketball-coach')),
						h('div', { style: { display: 'flex', gap: '6px', flexWrap: 'wrap' } }, team.next.map((x) => h('button', { key: x.date + x.start_time, type: 'button', onClick: () => set({ date: x.date, start_time: x.start_time, end_time: x.end_time, location: x.location_id ? String(x.location_id) : f.location }), style: spPill(f.date === x.date && f.start_time === x.start_time) }, trDate(x.date) + ' ' + x.start_time)))),
					h('div', { style: { display: 'grid', gridTemplateColumns: 'minmax(0, 2fr) minmax(0, 1fr) minmax(0, 1fr)', gap: '10px' } },
						h(Field, { label: __('Datum', 'online-basketball-coach') }, h('input', { className: 'obc-input', type: 'date', value: f.date, onChange: (e) => set({ date: e.target.value }) })),
						h(Field, { label: __('Van', 'online-basketball-coach') }, h('input', { className: 'obc-input', type: 'time', value: f.start_time, onChange: (e) => set({ start_time: e.target.value }) })),
						h(Field, { label: __('Tot', 'online-basketball-coach') }, h('input', { className: 'obc-input', type: 'time', value: f.end_time, onChange: (e) => set({ end_time: e.target.value }) }))),
					h(Field, { label: __('Locatie', 'online-basketball-coach') }, h('select', { className: 'obc-input', value: f.location, onChange: (e) => set({ location: e.target.value }) },
						h('option', { value: '' }, locations.length ? __('Geen locatie', 'online-basketball-coach') : __('Nog geen locaties (voeg ze toe bij Teams)', 'online-basketball-coach')),
						locations.map((l) => h('option', { key: l.id, value: l.id }, l.name)))),
					h(Field, { label: __('Opbouw', 'online-basketball-coach') }, h('select', { className: 'obc-input', value: f.from, onChange: (e) => set({ from: e.target.value }) },
						h('option', { value: '' }, __('Standaard: warming-up, kern, partijvorm, afsluiting', 'online-basketball-coach')),
						init && init.blocks && h('option', { value: 'example' }, init.label || sprintf(__('Voorbeeldtraining: %s', 'online-basketball-coach'), (init.title || '').replace(/^[^:]*:\s*/, ''))),
						templates.map((t) => h('option', { key: t.id, value: t.id }, sprintf(__('Sjabloon: %s', 'online-basketball-coach'), t.title))))))));
	}

	/* ---------- playbook: plays per team in steps (diagram + explanation) ---------- */

	const PB_STATUS = { new: [__('Nieuw', 'online-basketball-coach'), 'accent'], practiced: [__('Geoefend', 'online-basketball-coach'), 'ok'] };
	const PB_AGAINST = { man: __('tegen man', 'online-basketball-coach'), zone: __('tegen zone', 'online-basketball-coach'), both: __('tegen man en zone', 'online-basketball-coach') };
	/** A step's diagram as svg markup, for the players' page (the server cleans it). */
	const pbSvg = (dg) => { try { return dg && wp.element.renderToString ? wp.element.renderToString(h(DiagramSvg, { value: dg })) : null; } catch (e) { return null; } };
	const pbThumb = (p) => { const st = p.steps.find((x) => x.diagram && (x.diagram.objects || []).some((o) => o.kind === 'line')) || p.steps[0]; return st && st.diagram; };
	const pbMeta = (p) => [plural(p.steps.length, __('%d stap', 'online-basketball-coach'), __('%d stappen', 'online-basketball-coach')), p.category === 'attack' || p.category === 'special' ? PB_AGAINST[p.against] : null, p.exercise_ids.length ? plural(p.exercise_ids.length, __('%d oefening', 'online-basketball-coach'), __('%d oefeningen', 'online-basketball-coach')) : null].filter(Boolean).join(' · ');

	function Playbook({ ctx }) {
		const [team, setTeam] = useState(null);
		const [s, , set] = useLoad(() => api(ctx.base + '/playbook' + qs({ team_id: team || '' })), [ctx.clubId, team]);
		const [cat, setCat] = useState('attack');
		const [open, setOpen] = useState(null);
		const [dlg, setDlg] = useState(null);
		const [from, setFrom] = useState('');
		const [err, setErr] = useState(null);
		const [note, setNote] = useState(null);
		const d = s.data;
		// Plays without drawings for the players' link (imported or older ones): draw and store them quietly.
		useEffect(() => {
			((d && d.items) || []).filter((p) => p.can_edit !== false && p.svg_missing).forEach((p) => {
				api(ctx.base + '/playbook/plays/' + p.id + '/svgs', { method: 'POST', data: { svgs: p.steps.map((x) => pbSvg(x.diagram)) } }).catch(() => null);
			});
		}, [d]);
		const page = (body, actions) => h(Page, { eyebrow: __('Playbook', 'online-basketball-coach'), title: d && d.team ? d.team.name : __('Playbook', 'online-basketball-coach'), actions }, body);
		if (s.error) return page(h(ErrorNote, { error: s.error }));
		if (!d) return page(h(Loading));
		if (!d.team) return page(h(Card, null, h(Empty, null, __('Je hebt dit seizoen nog geen team. Een playbook hoort bij een team: maak er een aan onder Teams.', 'online-basketball-coach'))));
		const rows = d.items.filter((p) => p.category === cat);
		const cur = open && open.id ? d.items.find((p) => p.id === open.id) : null;
		const catName = (d.categories.find((c) => c.key === cat) || {}).name || '';
		const practiced = d.items.filter((p) => p.status === 'practiced');
		const copy = () => api(ctx.base + '/playbook/copy', { method: 'POST', data: { team_id: d.team.id, from_team_id: +from } }).then((r) => { set(r); setNote(r.notice); setFrom(''); }, setErr);
		const actions = h('span', { className: 'obc-inline', style: { flexWrap: 'wrap' } },
			d.teams.length > 1 && h('select', { className: 'obc-input', value: d.team.id, onChange: (e) => { setOpen(null); setTeam(+e.target.value); }, 'aria-label': __('Team', 'online-basketball-coach'), style: { width: 'auto' } }, d.teams.map((t) => h('option', { key: t.id, value: t.id }, t.name))),
			d.share && h(Btn, { onClick: () => setDlg('share') }, d.share.on ? __('Spelers lezen mee', 'online-basketball-coach') : __('Spelerslink', 'online-basketball-coach')),
			practiced.length > 0 && (CFG.demo ? demoPdf(__('Spelerskaarten', 'online-basketball-coach')) : h(Btn, { onClick: () => setDlg('print') }, __('Spelerskaarten', 'online-basketball-coach'))),
			d.items.length > 0 && h(Btn, { onClick: () => exchangeExport(ctx, { team_id: d.team.id }).then(() => null, setErr) }, __('Exporteren', 'online-basketball-coach')),
			d.can_edit && h(Btn, { onClick: () => setDlg('import') }, __('Importeren', 'online-basketball-coach')),
			d.can_edit && h(Btn, { kind: 'primary', onClick: () => setOpen({ edit: true }) }, __('+ Play', 'online-basketball-coach')));
		// The players' link of one play: copy it to share in the team's group (only while the team link is on).
		const copyLink = (url) => { const ask = () => window.prompt(__('Kopieer de link van deze play', 'online-basketball-coach'), url); try { navigator.clipboard.writeText(url).then(() => window.alert(__('De link van deze play is gekopieerd. Spelers zien met deze link alleen deze play, zolang de spelerslink van het team aan staat.', 'online-basketball-coach')), ask); } catch (e) { ask(); } };
		return page(h('div', { className: 'obc-stack' },
			h('p', { className: 'obc-hint', style: { margin: 0 } }, __('Plays van het team, stap voor stap: elke stap is een diagram dat verdergaat waar de vorige stopte, met een korte uitleg.', 'online-basketball-coach') ),
			h(ErrorNote, { error: err, onClose: () => setErr(null) }),
			note && h(Alert, { tone: 'ok', onClose: () => setNote(null) }, note),
			!d.can_edit && h(Alert, { tone: 'info' }, d.teams.some((t) => t.mine) ? __('Kies een eigen team om plays te maken.', 'online-basketball-coach') : __('Maak eerst een team aan onder Teams om plays te maken.', 'online-basketball-coach')),
			h(Tabs, { tabs: d.categories.map((c) => [c.key, c.name + ' · ' + d.items.filter((p) => p.category === c.key).length]), value: cat, onChange: setCat }),
			rows.length ? h('div', { style: { display: 'grid', gridTemplateColumns: 'repeat(auto-fill, minmax(230px, 1fr))', gap: '16px' } }, rows.map((p) => h('button', { key: p.id, type: 'button', onClick: () => setOpen({ id: p.id }), style: { textAlign: 'left', font: 'inherit', color: 'var(--obc-ink)', background: 'var(--obc-surface, #fff)', border: '1px solid var(--obc-line)', borderRadius: '10px', padding: 0, overflow: 'hidden', cursor: 'pointer', display: 'flex', flexDirection: 'column' } },
				h('div', { style: { borderBottom: '1px solid var(--obc-line)', background: '#fff' } }, pbThumb(p) ? h(DiagramSvg, { value: pbThumb(p), maxHeight: 220 }) : h('div', { style: { height: '120px', display: 'flex', alignItems: 'center', justifyContent: 'center' }, className: 'obc-muted obc-small' }, __('Nog geen diagram', 'online-basketball-coach'))),
				h('span', { style: { padding: '12px 14px', display: 'flex', flexDirection: 'column', gap: '5px' } },
					h('span', { style: { display: 'flex', flexWrap: 'wrap', justifyContent: 'space-between', gap: '6px', alignItems: 'flex-start' } }, h('strong', { style: { fontSize: '15.5px', lineHeight: 1.25 } }, p.title), h(Badge, { tone: PB_STATUS[p.status][1] }, PB_STATUS[p.status][0])),
					p.call_name && h('span', { className: 'obc-mono', style: { fontSize: '12.5px', color: '#b44a0f' } }, '“' + p.call_name + '”'),
					h('span', { className: 'obc-muted obc-small' }, pbMeta(p))))))
				: h(Card, null, h(Empty, null, d.can_edit ? sprintf(__('Nog geen plays in %s. Voeg de eerste toe met + Play.', 'online-basketball-coach'), catName.toLowerCase()) : sprintf(__('Nog geen plays in %s.', 'online-basketball-coach'), catName.toLowerCase()))),
			d.can_edit && !d.items.length && d.copy_from.length > 0 && h(Card, { title: __('Plays overnemen', 'online-basketball-coach') },
				h('p', { className: 'obc-hint' }, __('Neem de plays over van een ander team dat je traint, bijvoorbeeld van vorig seizoen. Ze krijgen de status Nieuw.', 'online-basketball-coach')),
				h('span', { className: 'obc-inline', style: { flexWrap: 'wrap' } }, h('select', { className: 'obc-input', value: from, onChange: (e) => setFrom(e.target.value), style: { width: 'auto' }, 'aria-label': __('Team', 'online-basketball-coach') }, h('option', { value: '' }, __('Kies een team', 'online-basketball-coach')), d.copy_from.map((t) => h('option', { key: t.id, value: t.id }, t.name))), h(Btn, { disabled: !from, onClick: copy }, __('Overnemen', 'online-basketball-coach')))),
			cur && !open.edit && h(PlayView, { ctx, d, play: cur, onClose: () => setOpen(null), onEdit: d.can_edit ? () => setOpen({ id: cur.id, edit: true }) : null, onTraining: () => setDlg({ training: cur.id }), onPrint: () => setDlg({ print: cur.id }),
				extra: d.share && d.share.plays && d.share.plays[cur.id] ? [[__('Link van deze play', 'online-basketball-coach'), () => copyLink(d.share.plays[cur.id])]] : [] }),
			open && open.edit && (!open.id || cur) && h(PlayEditor, { key: 'e' + (open.id || 'new'), ctx, d, play: cur, cat, onClose: () => setOpen(cur ? { id: cur.id } : null), onSaved: (r, id) => { set(r); setOpen(id ? { id } : null); if (r.item_id && !cur) { const p = r.items.find((x) => x.id === r.item_id); if (p) setCat(p.category); } } }),
			dlg === 'share' && h(PlaybookShare, { ctx, d, onClose: () => setDlg(null), onDone: set }),
			dlg === 'import' && h(ExchangeImport, { ctx, teams: d.teams.filter((t) => t.mine), teamId: d.team.id, onClose: () => setDlg(null), onDone: (r) => { setDlg(null); if (r && r.plays_added) setNote(plural(r.plays_added, __('%d play geïmporteerd, met status Nieuw.', 'online-basketball-coach'), __('%d plays geïmporteerd, met status Nieuw.', 'online-basketball-coach'))); api(ctx.base + '/playbook' + qs({ team_id: d.team.id })).then(set, () => null); } }),
			dlg && dlg.training && h(PlayToTraining, { ctx, play: d.items.find((p) => p.id === dlg.training), teamId: d.team.id, onClose: () => setDlg(null) }),
			(dlg === 'print' || (dlg && dlg.print)) && h(PlaybookPrint, { ctx, d, plays: dlg === 'print' ? practiced : d.items.filter((p) => p.id === dlg.print), onClose: () => setDlg(null) })),
			actions);
	}

	/** A play step by step, full screen: arrows or the buttons browse, Afspelen goes through the steps by itself. */
	function PlayView({ ctx, d, play, onClose, onEdit, onTraining, onPrint, extra }) {
		const [i, setI] = useState(0);
		const [run, setRun] = useState(false);
		const n = play.steps.length;
		const closeRef = useRef(onClose);
		closeRef.current = onClose;
		useEffect(() => {
			const key = (e) => { if (e.key === 'Escape') { e.stopPropagation(); closeRef.current(); } else if (e.key === 'ArrowRight') { setRun(false); setI((x) => Math.min(n - 1, x + 1)); } else if (e.key === 'ArrowLeft') { setRun(false); setI((x) => Math.max(0, x - 1)); } };
			window.addEventListener('keydown', key, true);
			return () => window.removeEventListener('keydown', key, true);
		}, [n]);
		useEffect(() => {
			if (!run) return undefined;
			const t = setInterval(() => setI((x) => { if (x >= n - 1) { setRun(false); return x; } return x + 1; }), 1800);
			return () => clearInterval(t);
		}, [run, n]);
		const st = play.steps[i] || { title: '', text: '', diagram: null };
		const btn = { border: '1px solid rgba(255,255,255,.3)', background: 'transparent', color: '#fff', borderRadius: '999px', padding: '11px 18px', font: 'inherit', fontSize: '15px', fontWeight: 600, cursor: 'pointer', minHeight: '44px' };
		const cat = (d.categories.find((c) => c.key === play.category) || {}).name;
		const el = h('div', { role: 'dialog', 'aria-modal': 'true', 'aria-label': play.title, className: 'obc-below-adminbar', style: { position: 'fixed', inset: 0, zIndex: 99990, background: '#0f2130', color: '#fff', display: 'flex', flexDirection: 'column', overflow: 'auto', fontFamily: 'inherit' } },
			h('div', { style: { display: 'flex', alignItems: 'center', gap: '12px', padding: '14px 20px', flexWrap: 'wrap' } },
				h('div', { style: { display: 'flex', flexDirection: 'column', flex: '1 1 240px', minWidth: 0 } },
					h('strong', { style: { fontSize: '22px', lineHeight: 1.2 } }, play.title),
					h('span', { style: { fontSize: '14px', color: '#9fb3c2' } }, [cat, (play.category === 'attack' || play.category === 'special') && PB_AGAINST[play.against], play.call_name && '“' + play.call_name + '”'].filter(Boolean).join(' · '))),
				n > 0 && h('span', { style: { fontFamily: 'monospace', fontSize: '14px', color: '#9fb3c2' } }, sprintf(__('Stap %1$d van %2$d', 'online-basketball-coach'), i + 1, n)),
				h('button', { type: 'button', onClick: onClose, 'aria-label': __('Sluiten', 'online-basketball-coach'), style: { width: '44px', height: '44px', borderRadius: '50%', border: 0, background: 'rgba(255,255,255,.12)', color: '#fff', fontSize: '22px', cursor: 'pointer' } }, '×')),
			n ? h('div', { style: { flex: 1, display: 'flex', flexWrap: 'wrap', gap: '24px', padding: '0 20px 12px', alignItems: 'center', justifyContent: 'center' } },
				h('div', { style: { flex: '1 1 480px', maxWidth: '760px', background: '#fff', borderRadius: '10px', overflow: 'hidden' } }, st.diagram ? h(DiagramSvg, { value: st.diagram, maxHeight: 'calc(100vh - 220px)' }) : h('div', { style: { padding: '40px', color: '#5b6b78', textAlign: 'center' } }, __('Geen diagram bij deze stap.', 'online-basketball-coach'))),
				h('div', { style: { flex: '1 1 280px', maxWidth: '420px', display: 'flex', flexDirection: 'column', gap: '10px' } },
					h('span', { style: { fontFamily: 'monospace', color: '#fc6719', fontSize: '15px' } }, sprintf(__('Stap %d', 'online-basketball-coach'), i + 1)),
					st.title && h('strong', { style: { fontSize: '28px', lineHeight: 1.15 } }, st.title),
					st.text && h('span', { style: { fontSize: '19px', lineHeight: 1.5, color: '#dfe8ee', whiteSpace: 'pre-wrap' } }, st.text),
					n > 1 && h('div', { style: { display: 'flex', flexDirection: 'column', gap: '2px', marginTop: '10px' } }, play.steps.map((x, k) => h('button', { key: k, type: 'button', onClick: () => { setRun(false); setI(k); }, style: { border: 0, background: 'none', font: 'inherit', textAlign: 'left', cursor: 'pointer', padding: '6px 0', fontSize: '15px', color: k === i ? '#fff' : '#7f95a6', display: 'flex', gap: '10px' } }, h('span', { style: { fontFamily: 'monospace', width: '22px' } }, k + 1), x.title || sprintf(__('Stap %d', 'online-basketball-coach'), k + 1)))))) : h('div', { style: { flex: 1, padding: '40px 20px', color: '#9fb3c2' } }, __('Deze play heeft nog geen stappen.', 'online-basketball-coach')),
			h('div', { style: { display: 'flex', alignItems: 'center', justifyContent: 'center', gap: '10px', padding: '12px 20px 20px', flexWrap: 'wrap' } },
				n > 1 && h('button', { type: 'button', onClick: () => { setRun(false); setI(Math.max(0, i - 1)); }, disabled: i === 0, style: Object.assign({}, btn, { opacity: i === 0 ? 0.4 : 1 }) }, '‹ ' + __('Vorige', 'online-basketball-coach')),
				n > 1 && h('button', { type: 'button', onClick: () => { if (run) setRun(false); else { if (i >= n - 1) setI(0); setRun(true); } }, style: Object.assign({}, btn, { background: '#fc6719', border: 0, fontWeight: 700, minWidth: '130px' }) }, run ? '❚❚ ' + __('Pauze', 'online-basketball-coach') : '▶ ' + __('Afspelen', 'online-basketball-coach')),
				n > 1 && h('button', { type: 'button', onClick: () => { setRun(false); setI(Math.min(n - 1, i + 1)); }, disabled: i >= n - 1, style: Object.assign({}, btn, { opacity: i >= n - 1 ? 0.4 : 1 }) }, __('Volgende', 'online-basketball-coach') + ' ›'),
				h('span', { style: { flex: '1 1 20px' } }),
				onEdit && h('button', { type: 'button', onClick: onEdit, style: btn }, __('Bewerken', 'online-basketball-coach')),
				onTraining && h('button', { type: 'button', onClick: onTraining, style: btn }, __('Aan training toevoegen', 'online-basketball-coach')),
				onPrint && (CFG.demo ? h('button', { type: 'button', disabled: true, style: Object.assign({}, btn, { opacity: 0.4 }) }, __('Afdrukken', 'online-basketball-coach')) : h('button', { type: 'button', onClick: onPrint, style: btn }, __('Afdrukken', 'online-basketball-coach'))),
				(extra || []).map(([label, fn], k) => h('button', { key: 'x' + k, type: 'button', onClick: fn, style: btn }, label))));
		return el;
	}

	let pbSeq = 0;
	/** Make or edit a play: data, steps (draw, explain, reorder) and links to principles and exercises. */
	function PlayEditor({ ctx, d, play, cat, onClose, onSaved }) {
		const [f, bind, setF] = useForm(play
			? { title: play.title, category: play.category, call_name: play.call_name, against: play.against, status: play.status, skill_ids: play.skill_ids, exercise_ids: play.exercise_ids, steps: play.steps.map((x) => Object.assign({ _k: 's' + (++pbSeq) }, x)) }
			: { title: '', category: cat || 'attack', call_name: '', against: 'man', status: 'new', skill_ids: [], exercise_ids: [], steps: [] });
		const [ex] = useLoad(() => api(ctx.base + '/exercises'), [ctx.clubId]);
		const [draw, setDraw] = useState(null);
		const [delErr, setDelErr] = useState(null);
		const set = (k, v) => setF((o) => Object.assign({}, o, { [k]: v }));
		const setStep = (i, patch) => set('steps', f.steps.map((x, j) => (j === i ? Object.assign({}, x, patch) : x)));
		const move = (i, dir) => { const l = f.steps.slice(); const [x] = l.splice(i, 1); l.splice(i + dir, 0, x); set('steps', l); };
		const [submit, busy, error] = useSubmit(() => api(ctx.base + '/playbook/plays' + (play ? '/' + play.id : ''), { method: play ? 'PATCH' : 'POST', data: Object.assign({}, f, { team_id: d.team.id, steps: f.steps.map((x) => ({ title: x.title || '', text: x.text || '', diagram: x.diagram || null, svg: pbSvg(x.diagram) })) }) }), (r) => onSaved(r, r.item_id || (play && play.id)));
		const del = () => { if (!window.confirm(sprintf(__('Play "%s" verwijderen?', 'online-basketball-coach'), play.title))) return; api(ctx.base + '/playbook/plays/' + play.id, { method: 'DELETE' }).then((r) => onSaved(r, null), setDelErr); };
		if (draw) {
			const last = f.steps.length ? f.steps[f.steps.length - 1].diagram : null;
			return h(DiagramEditor, { ctx, recognize: null, value: draw.idx === 'new' ? dgFollow(last) : f.steps[draw.idx].diagram, onCancel: () => setDraw(null), onSave: (val) => { set('steps', draw.idx === 'new' ? f.steps.concat([{ _k: 's' + (++pbSeq), title: '', text: '', diagram: val }]) : f.steps.map((x, j) => (j === draw.idx ? Object.assign({}, x, { diagram: val }) : x))); setDraw(null); } });
		}
		const exd = ex.data;
		const seg = (k, opts) => h('div', { className: 'obc-seg', role: 'radiogroup' }, opts.map(([v, l]) => h('button', { key: v, type: 'button', role: 'radio', 'aria-checked': f[k] === v, className: cx('obc-seg__btn', f[k] === v && 'is-active'), onClick: () => set(k, v) }, l)));
		return h(Dialog, {
			title: play ? __('Play bewerken', 'online-basketball-coach') : __('Nieuwe play', 'online-basketball-coach'), eyebrow: h('span', { className: 'obc-muted obc-small' }, sprintf(__('Playbook %s', 'online-basketball-coach'), d.team.name)), onClose,
			foot: h(Fragment, null,
				play && h(Btn, { kind: 'danger', disabled: busy, onClick: del }, __('Verwijderen', 'online-basketball-coach')),
				h('span', { style: { flex: 1 } }),
				h(Btn, { kind: 'ghost', onClick: onClose }, __('Annuleren', 'online-basketball-coach')),
				h(Btn, { kind: 'primary', disabled: busy || !f.title.trim(), onClick: submit }, busy ? __('Bezig…', 'online-basketball-coach') : play ? __('Opslaan', 'online-basketball-coach') : __('Toevoegen', 'online-basketball-coach'))),
		},
			h('div', { style: { padding: '0 26px' } }, h(ErrorNote, { error: error || delErr, onClose: () => setDelErr(null) })),
			h('div', { className: 'obc-dialog__body' },
				h('div', { style: { display: 'flex', flexDirection: 'column', gap: '14px', minWidth: 0 } },
					h(Field, { label: __('Naam', 'online-basketball-coach') }, h('input', Object.assign({ className: 'obc-input', maxLength: 160, autoFocus: !play, placeholder: __('Bijv. Horns Flare', 'online-basketball-coach') }, bind('title')))),
					h('section', { style: { display: 'flex', flexDirection: 'column', gap: '10px' } },
						h('h3', { className: 'obc-dialog__label' }, __('Stappen', 'online-basketball-coach')),
						f.steps.map((x, i) => h('div', { key: x._k, style: { display: 'grid', gridTemplateColumns: 'minmax(0, 220px) minmax(0, 1fr)', gap: '12px', border: '1px solid var(--obc-line)', borderRadius: '10px', padding: '10px' } },
							h('button', { type: 'button', onClick: () => setDraw({ idx: i }), title: __('Tekenen', 'online-basketball-coach'), style: { padding: 0, border: '1px solid var(--obc-line)', borderRadius: '6px', background: '#fff', cursor: 'pointer', overflow: 'hidden', alignSelf: 'start' } }, x.diagram ? h(DiagramSvg, { value: x.diagram, maxHeight: 200 }) : h('span', { className: 'obc-muted obc-small', style: { display: 'block', padding: '30px 10px' } }, __('Tekenen', 'online-basketball-coach'))),
							h('div', { style: { display: 'flex', flexDirection: 'column', gap: '6px', minWidth: 0 } },
								h('span', { style: { display: 'flex', gap: '8px', alignItems: 'center' } }, h('span', { className: 'obc-mono', style: { color: '#b44a0f', fontWeight: 700 } }, i + 1), h('input', { className: 'obc-input', maxLength: 80, value: x.title || '', placeholder: __('Titel, bijv. Entry', 'online-basketball-coach'), 'aria-label': sprintf(__('Titel stap %d', 'online-basketball-coach'), i + 1), onChange: (e) => setStep(i, { title: e.target.value }) })),
								h('textarea', { className: 'obc-input', rows: 3, maxLength: 1000, value: x.text || '', placeholder: __('Wat gebeurt er in deze stap?', 'online-basketball-coach'), 'aria-label': sprintf(__('Uitleg stap %d', 'online-basketball-coach'), i + 1), onChange: (e) => setStep(i, { text: e.target.value }) }),
								h('span', { className: 'obc-inline', style: { flexWrap: 'wrap', gap: '4px' } },
									h(Btn, { size: 'sm', kind: 'ghost', onClick: () => setDraw({ idx: i }) }, __('Tekenen', 'online-basketball-coach')),
									i > 0 && h(Btn, { size: 'sm', kind: 'ghost', onClick: () => move(i, -1), 'aria-label': __('Omhoog', 'online-basketball-coach') }, '↑'),
									i < f.steps.length - 1 && h(Btn, { size: 'sm', kind: 'ghost', onClick: () => move(i, 1), 'aria-label': __('Omlaag', 'online-basketball-coach') }, '↓'),
									h(Btn, { size: 'sm', kind: 'ghost', onClick: () => window.confirm(__('Deze stap verwijderen?', 'online-basketball-coach')) && set('steps', f.steps.filter((_, j) => j !== i)) }, __('Verwijderen', 'online-basketball-coach')))))),
						f.steps.length < 12 && h('div', null, h(Btn, { onClick: () => setDraw({ idx: 'new' }) }, __('+ Stap tekenen', 'online-basketball-coach'))),
						h('span', { className: 'obc-muted obc-small' }, __('Een nieuwe stap begint met de spelers en lijnen van de vorige stap. Verplaats de spelers en teken de volgende acties.', 'online-basketball-coach')))),
				h('div', { style: { display: 'flex', flexDirection: 'column', gap: '16px', minWidth: 0 } },
					h(Field, { label: __('Categorie', 'online-basketball-coach') }, h('select', Object.assign({ className: 'obc-input' }, bind('category')), d.categories.map((c) => h('option', { key: c.key, value: c.key }, c.name)))),
					h(Field, { label: __('Roepnaam of signaal (optioneel)', 'online-basketball-coach') }, h('input', Object.assign({ className: 'obc-input', maxLength: 120, placeholder: __('Bijv. Horns – vuist omhoog', 'online-basketball-coach') }, bind('call_name')))),
					(f.category === 'attack' || f.category === 'special') && h('div', { className: 'obc-field' }, h('span', { className: 'obc-field__label' }, __('Tegen', 'online-basketball-coach')), seg('against', [['man', __('Man', 'online-basketball-coach')], ['zone', __('Zone', 'online-basketball-coach')], ['both', __('Beide', 'online-basketball-coach')]])),
					h('div', { className: 'obc-field' }, h('span', { className: 'obc-field__label' }, __('Status', 'online-basketball-coach')), seg('status', [['new', __('Nieuw', 'online-basketball-coach')], ['practiced', __('Geoefend', 'online-basketball-coach')]]), h('span', { className: 'obc-muted obc-small' }, __('Op de spelerslink staan alleen geoefende plays.', 'online-basketball-coach'))),
					h('section', { style: { display: 'flex', flexDirection: 'column', gap: '8px' } },
						h('h3', { className: 'obc-dialog__label' }, __('Spelprincipes en vaardigheden', 'online-basketball-coach')),
						exd && f.skill_ids.length > 0 && h('div', { className: 'obc-exchips' }, f.skill_ids.map((id) => exd.skills.find((x) => x.id === id)).filter(Boolean).map((x) => skillChip(x, () => set('skill_ids', f.skill_ids.filter((y) => y !== x.id))))),
						exd ? h(SearchPick, { items: exd.skills.map((x) => ({ id: x.id, title: x.title, meta: x.type ? x.type.name : '', text: x.type ? x.type.name : '' })), exclude: f.skill_ids, placeholder: __('+ Vaardigheid zoeken en koppelen', 'online-basketball-coach'), onPick: (x) => set('skill_ids', f.skill_ids.concat([x.id])) }) : h(Loading)),
					h('section', { style: { display: 'flex', flexDirection: 'column', gap: '8px' } },
						h('h3', { className: 'obc-dialog__label' }, __('Inoefenen met', 'online-basketball-coach')),
						exd && f.exercise_ids.map((id) => exd.items.find((x) => x.id === id)).filter(Boolean).map((x) => h('div', { key: x.id, className: 'obc-inline', style: { justifyContent: 'space-between', border: '1px solid var(--obc-line)', borderRadius: '8px', padding: '6px 10px' } }, h('span', { style: { fontWeight: 600 } }, x.title), h(Btn, { size: 'sm', kind: 'ghost', onClick: () => set('exercise_ids', f.exercise_ids.filter((y) => y !== x.id)) }, '×'))),
						exd ? h(SearchPick, { items: exd.items.map((x) => { const ph = exd.phases.find((p) => p.key === x.phase); return { id: x.id, title: x.title, meta: [ph && ph.name, (x.tags || []).map((t) => '#' + t).join(' ')].filter(Boolean).join(' · '), text: [ph && ph.name, (x.tags || []).join(' '), exSkills(exd, x).map((k) => k.title).join(' ')].join(' ') }; }), exclude: f.exercise_ids, placeholder: __('+ Oefening zoeken en koppelen', 'online-basketball-coach'), onPick: (x) => set('exercise_ids', f.exercise_ids.concat([x.id])) }) : h(Loading),
						h('span', { className: 'obc-muted obc-small' }, __('Bij Aan training toevoegen komen de gekoppelde oefeningen mee.', 'online-basketball-coach'))))));
	}

	/** The play in a training of the team (or one of your templates): as a part with its steps, plus its exercises. */
	function PlayToTraining({ ctx, play, teamId, onClose }) {
		const [s] = useLoad(() => api(ctx.base + '/trainings' + qs({ season_id: ctx.seasonId || '' })), [ctx.clubId, ctx.seasonId]);
		const [target, setTarget] = useState('');
		const [block, setBlock] = useState(null);
		const [done, setDone] = useState(null);
		const d = s.data;
		const coming = d ? d.items.filter((x) => x.can_edit && x.status === 'planned' && x.date >= d.today && x.team && x.team.id === teamId) : [];
		const tpls = d ? d.templates : [];
		useEffect(() => { if (d && !target) setTarget(coming[0] ? String(coming[0].id) : tpls[0] ? String(tpls[0].id) : ''); }, [d]);
		const tid = +target || 0;
		const [t] = useLoad(() => (tid ? api(ctx.base + '/trainings/' + tid) : Promise.resolve(null)), [tid]);
		const cur = tid && t.data && t.data.item && t.data.item.id === tid ? t.data.item : null;
		const names = cur ? cur.blocks.map((b) => b.name) : [];
		const blk = block != null && block < names.length ? block : names.length > 1 ? 1 : 0;
		const label = (x) => (x.template ? x.title : trCap(trDate(x.date)) + (x.title ? ' · ' + x.title : ''));
		const [submit, busy, error] = useSubmit(() => api(ctx.base + '/playbook/plays/' + play.id + '/training', { method: 'POST', data: { training_id: tid, block: blk } }), setDone);
		if (done) return h(Dialog, { title: __('Toegevoegd aan training', 'online-basketball-coach'), narrow: true, onClose, foot: h(Fragment, null, h('span', { style: { flex: 1 } }), h(Btn, { kind: 'ghost', onClick: onClose }, __('Sluiten', 'online-basketball-coach')), h('a', { className: 'obc-btn obc-btn--primary', href: '#/trainingen/' + done.item.id }, __('Training openen', 'online-basketball-coach'))) },
			h('div', { className: 'obc-dialog__body obc-dialog__body--single' }, h('p', { style: { margin: 0 } }, sprintf(__('"%1$s" staat nu in %2$s, blok %3$s, met de gekoppelde oefeningen.', 'online-basketball-coach'), play.title, label(done.item), (done.item.blocks[done.block] || {}).name || ''))));
		return h(Dialog, { title: __('Aan training toevoegen', 'online-basketball-coach'), eyebrow: h('span', { className: 'obc-muted obc-small' }, play.title), narrow: true, onClose,
			foot: h(Fragment, null, h('span', { style: { flex: 1 } }), h(Btn, { kind: 'ghost', onClick: onClose }, __('Annuleren', 'online-basketball-coach')), h(Btn, { kind: 'primary', disabled: busy || !cur, onClick: submit }, busy ? __('Bezig…', 'online-basketball-coach') : __('Toevoegen', 'online-basketball-coach'))) },
			h('div', { className: 'obc-dialog__body obc-dialog__body--single' }, h('div', { style: { display: 'flex', flexDirection: 'column', gap: '14px' } },
				h(ErrorNote, { error: error || s.error }),
				!d ? h(Loading) : !coming.length && !tpls.length ? h('p', { className: 'obc-muted', style: { margin: 0 } }, __('Er is nog geen komende training van dit team. Maak eerst een training onder Trainingen.', 'online-basketball-coach'))
					: h(Fragment, null,
						h(Field, { label: __('Training', 'online-basketball-coach') }, h('select', { className: 'obc-input', value: target, onChange: (e) => { setTarget(e.target.value); setBlock(null); } },
							coming.length > 0 && h('optgroup', { label: __('Komende trainingen', 'online-basketball-coach') }, coming.map((x) => h('option', { key: x.id, value: x.id }, label(x)))),
							tpls.length > 0 && h('optgroup', { label: __('Mijn sjablonen', 'online-basketball-coach') }, tpls.map((x) => h('option', { key: x.id, value: x.id }, x.title))))),
						tid > 0 && !cur && h(Loading),
						names.length > 0 && h(Field, { label: __('Blok', 'online-basketball-coach') }, h('select', { className: 'obc-input', value: blk, onChange: (e) => setBlock(+e.target.value) }, names.map((nm, k) => h('option', { key: k, value: k }, nm)))),
						h('span', { className: 'obc-muted obc-small' }, __('De play komt als onderdeel met de stappen en diagrammen onderaan het blok, gevolgd door de gekoppelde oefeningen.', 'online-basketball-coach'))))));
	}

	/** The players' link: a read-only page with the practiced plays; off, on or a new link. */
	/* ---------- exchange file: exercises and plays out of this app and into this app or TC Portaal (and back) ---------- */

	/** Ask the server for the export file and hand it to the browser as a download. */
	function exchangeExport(ctx, data) {
		return api(ctx.base + '/exchange/export', { method: 'POST', data }).then((r) => {
			const url = URL.createObjectURL(new Blob([JSON.stringify(r.document)], { type: 'application/json' }));
			const a = document.createElement('a');
			a.href = url; a.download = r.filename; document.body.appendChild(a); a.click(); a.remove();
			setTimeout(() => URL.revokeObjectURL(url), 4000);
			return r;
		});
	}

	/** Import an export file: read it, show what comes in (a dry run), then add it. Plays go to a team you train. */
	function ExchangeImport({ ctx, teams, teamId, onClose, onDone }) {
		const [doc, setDoc] = useState(null);
		const [name, setName] = useState('');
		const [check, setCheck] = useState(null);
		const [team, setTeam] = useState(teamId || (teams && teams[0] ? teams[0].id : ''));
		const [busy, setBusy] = useState(false);
		const [err, setErr] = useState(null);
		const [done, setDone] = useState(null);
		const read = (file) => {
			if (!file) return;
			setErr(null); setCheck(null); setDoc(null); setName(file.name);
			const fr = new FileReader();
			fr.onload = () => {
				let parsed = null;
				try { parsed = JSON.parse(String(fr.result)); } catch (e) { parsed = null; }
				if (!parsed || parsed.format !== 'basketball-coach-exchange') { setErr({ message: __('Dit is geen exportbestand van oefeningen of plays.', 'online-basketball-coach') }); return; }
				setDoc(parsed); setBusy(true);
				api(ctx.base + '/exchange/import', { method: 'POST', data: { document: parsed, dry_run: true } }).then((r) => { setBusy(false); setCheck(r); }, (e) => { setBusy(false); setErr(e); });
			};
			fr.readAsText(file);
		};
		const go = () => {
			setBusy(true); setErr(null);
			api(ctx.base + '/exchange/import', { method: 'POST', data: { document: doc, team_id: check.plays ? +team : 0 } }).then((r) => { setBusy(false); setDone(r); }, (e) => { setBusy(false); setErr(e); });
		};
		const r = done || check;
		const needTeam = check && check.plays > 0 && !done;
		return h(Dialog, { title: __('Importeren', 'online-basketball-coach'), narrow: true, onClose: () => (done ? onDone(done) : onClose()), foot: h(Fragment, null, h('span', { style: { flex: 1 } }),
			done ? h(Btn, { kind: 'primary', onClick: () => onDone(done) }, __('Klaar', 'online-basketball-coach'))
				: h(Fragment, null, h(Btn, { kind: 'ghost', onClick: onClose }, __('Annuleren', 'online-basketball-coach')),
					h(Btn, { kind: 'primary', disabled: busy || !check || (check.exercises_added + check.plays + (check.wiki_added || 0) === 0) || (needTeam && !team), onClick: go }, busy && check ? __('Bezig…', 'online-basketball-coach') : __('Importeren', 'online-basketball-coach')))) },
			h('div', { className: 'obc-dialog__body obc-dialog__body--single' }, h('div', { style: { display: 'flex', flexDirection: 'column', gap: '12px' } },
				!done && h('p', { style: { margin: 0 } }, __('Kies een exportbestand (.json) van Online Basketball Coach of TC Portaal. Oefeningen komen bij je eigen oefeningen, plays bij het team dat je kiest en wikipagina\'s in je wiki. Vaardigheden worden op naam gekoppeld, leeftijdscategorieën op code.', 'online-basketball-coach')),
				!done && h('input', { type: 'file', accept: '.json,application/json', className: 'obc-input', onChange: (e) => read(e.target.files && e.target.files[0]), 'aria-label': __('Exportbestand', 'online-basketball-coach') }),
				h(ErrorNote, { error: err, onClose: () => setErr(null) }),
				busy && !check && h(Loading),
				r && h('ul', { style: { margin: 0, paddingLeft: '20px' } },
					(r.exercises > 0 || !r.wiki) && h('li', null, done ? plural(r.exercises_added, __('%d oefening toegevoegd.', 'online-basketball-coach'), __('%d oefeningen toegevoegd.', 'online-basketball-coach')) : sprintf(__('%1$s in %2$s, waarvan %3$d nieuw.', 'online-basketball-coach'), plural(r.exercises, __('%d oefening', 'online-basketball-coach'), __('%d oefeningen', 'online-basketball-coach')), name, r.exercises_added)),
					r.wiki > 0 && h('li', null, done ? plural(r.wiki_added, __('%d wikipagina toegevoegd.', 'online-basketball-coach'), __('%d wikipagina\'s toegevoegd.', 'online-basketball-coach')) : sprintf(__('%1$s, waarvan %2$d nieuw.', 'online-basketball-coach'), plural(r.wiki, __('%d wikipagina', 'online-basketball-coach'), __('%d wikipagina\'s', 'online-basketball-coach')), r.wiki_added)),
					r.wiki_exist > 0 && h('li', null, plural(r.wiki_exist, __('%d wikipagina bestaat al onder dezelfde titel en wordt niet dubbel toegevoegd.', 'online-basketball-coach'), __('%d wikipagina\'s bestaan al onder dezelfde titel en worden niet dubbel toegevoegd.', 'online-basketball-coach'))),
					r.exercises_exist > 0 && h('li', null, plural(r.exercises_exist, __('%d oefening staat er al onder dezelfde naam en wordt niet dubbel toegevoegd.', 'online-basketball-coach'), __('%d oefeningen staan er al onder dezelfde naam en worden niet dubbel toegevoegd.', 'online-basketball-coach'))),
					r.plays > 0 && h('li', null, done ? plural(r.plays_added, __('%d play toegevoegd, met status Nieuw.', 'online-basketball-coach'), __('%d plays toegevoegd, met status Nieuw.', 'online-basketball-coach')) : plural(r.plays, __('%d play', 'online-basketball-coach'), __('%d plays', 'online-basketball-coach'))),
					r.unknown_skills.length > 0 && h('li', null, __('Deze vaardigheden staan niet in je bibliotheek en worden niet gekoppeld:', 'online-basketball-coach') + ' ' + r.unknown_skills.join(', '))),
				needTeam && (teams && teams.length ? h(Field, { label: __('Plays toevoegen aan team', 'online-basketball-coach') }, h('select', { className: 'obc-input', value: team, onChange: (e) => setTeam(e.target.value) }, teams.map((t) => h('option', { key: t.id, value: t.id }, t.name))))
					: h(Alert, { tone: 'info' }, __('Het bestand bevat plays. Die kun je alleen importeren bij een team dat je traint; importeer ze vanuit het Playbook. Nu worden alleen de oefeningen toegevoegd.', 'online-basketball-coach'))),
				done && done.errors.length > 0 && h(Alert, { tone: 'warn' }, __('Niet gelukt:', 'online-basketball-coach') + ' ' + done.errors.join('; ')))));
	}

	function PlaybookShare({ ctx, d, onClose, onDone }) {
		const [busy, setBusy] = useState(false);
		const [err, setErr] = useState(null);
		const [copied, setCopied] = useState(false);
		const call = (data) => { setBusy(true); setErr(null); api(ctx.base + '/playbook/share', { method: 'POST', data: Object.assign({ team_id: d.team.id }, data) }).then((r) => { setBusy(false); onDone(r); }, (e) => { setBusy(false); setErr(e); }); };
		const on = d.share && d.share.on;
		const copyUrl = () => { try { navigator.clipboard.writeText(d.share.url).then(() => setCopied(true)); } catch (e) { window.prompt(__('Kopieer de link', 'online-basketball-coach'), d.share.url); } };
		return h(Dialog, { title: __('Spelers lezen mee', 'online-basketball-coach'), narrow: true, onClose, foot: h(Fragment, null, h('span', { style: { flex: 1 } }), h(Btn, { kind: 'ghost', onClick: onClose }, __('Sluiten', 'online-basketball-coach'))) },
			h('div', { className: 'obc-dialog__body obc-dialog__body--single' }, h('div', { style: { display: 'flex', flexDirection: 'column', gap: '12px' } },
				h(ErrorNote, { error: err, onClose: () => setErr(null) }),
				h('p', { style: { margin: 0 } }, __('Spelers hebben geen account. Met deze link zien ze de geoefende plays van het team, stap voor stap, ook op hun telefoon. Deel de link alleen in de groep van het team.', 'online-basketball-coach')),
				on && h('p', { className: 'obc-small', style: { margin: 0, color: 'var(--obc-ink-2)' } }, __('Wil je één play delen? Open de play en kies Link van deze play. Die link werkt zolang deze link werkt.', 'online-basketball-coach')),
				on ? h(Fragment, null,
					h('div', { className: 'obc-inline' }, h('input', { className: 'obc-input', readOnly: true, value: d.share.url, onFocus: (e) => e.target.select(), 'aria-label': __('Spelerslink', 'online-basketball-coach'), style: { flex: 1, minWidth: 0 } }), h(Btn, { onClick: copyUrl }, copied ? __('Gekopieerd', 'online-basketball-coach') : __('Kopiëren', 'online-basketball-coach'))),
					h('span', { className: 'obc-inline', style: { flexWrap: 'wrap' } },
						h('a', { className: 'obc-btn obc-btn--secondary obc-btn--sm', href: d.share.url, target: '_blank', rel: 'noopener' }, __('Bekijken', 'online-basketball-coach')),
						h(Btn, { size: 'sm', disabled: busy, onClick: () => window.confirm(__('Een nieuwe link maken? De oude link werkt dan niet meer.', 'online-basketball-coach')) && call({ on: true, renew: true }) }, __('Nieuwe link', 'online-basketball-coach')),
						h(Btn, { size: 'sm', kind: 'danger', disabled: busy, onClick: () => call({ on: false }) }, __('Link uitzetten', 'online-basketball-coach'))))
					: h('div', null, h(Btn, { kind: 'primary', disabled: busy, onClick: () => call({ on: true }) }, __('Link aanmaken', 'online-basketball-coach'))))));
	}

	/** Player cards: one sheet per play with the club logo and every step (browser print → pdf). */
	function PlaybookPrint({ ctx, d, plays, onClose }) {
		useEffect(() => {
			const key = (e) => { if (e.key === 'Escape') onClose(); };
			document.addEventListener('keydown', key);
			return () => { document.removeEventListener('keydown', key); document.body.classList.remove('obc-print-ex'); };
		}, []);
		const doPrint = () => printPage({ club: ctx.club });
		const el = h('div', { className: 'obc-exprint', style: { zIndex: 99995 } },
			h('div', { className: 'obc-exprint__bar' }, h('strong', { style: { flex: 1 } }, __('Afdrukvoorbeeld', 'online-basketball-coach')), h(Btn, { onClick: onClose }, __('Sluiten', 'online-basketball-coach')), h(Btn, { kind: 'primary', onClick: doPrint }, __('Afdrukken of PDF opslaan', 'online-basketball-coach'))),
			plays.map((p, k) => h('article', { key: p.id, className: 'obc-exprint__sheet', style: k < plays.length - 1 ? { breakAfter: 'page', pageBreakAfter: 'always', marginBottom: '24px' } : null },
				h('header', { className: 'obc-exprint__head' },
					h('div', { className: 'obc-exprint__club' }, ctx.club.logo_url && h('img', { src: ctx.club.logo_url, alt: '' }), h('div', null, h('strong', null, ctx.club.name), h('span', null, [sprintf(__('Playbook %s', 'online-basketball-coach'), d.team.name), (d.categories.find((c) => c.key === p.category) || {}).name, (p.category === 'attack' || p.category === 'special') && PB_AGAINST[p.against]].filter(Boolean).join(' · ')))),
					h('h1', null, p.title),
					p.call_name && h('p', { style: { margin: 0, fontFamily: 'monospace' } }, '“' + p.call_name + '”')),
				h('div', { style: { display: 'grid', gridTemplateColumns: 'repeat(2, minmax(0, 1fr))', gap: '12px 16px' } }, p.steps.map((x, i) => h('figure', { key: i, style: { margin: 0, display: 'flex', flexDirection: 'column', gap: '4px', breakInside: 'avoid' } },
					x.diagram && h('div', { style: { border: '1px solid #d3d7de' } }, h(DiagramSvg, { value: x.diagram, maxHeight: 260 })),
					h('figcaption', { style: { fontSize: '12.5px', lineHeight: 1.45 } }, h('strong', null, (i + 1) + '. ' + (x.title ? x.title + '. ' : '')), x.text)))))));
		return el;
	}

	function Trainings({ ctx }) {
		const [s] = useLoad(() => api(ctx.base + '/trainings' + qs({ season_id: ctx.seasonId || '' })), [ctx.clubId, ctx.seasonId]);
		const [making, setMaking] = useState(() => { try { const x = JSON.parse(window.sessionStorage.getItem(TR_NEW) || 'null'); window.sessionStorage.removeItem(TR_NEW); return x; } catch (e) { return null; } });
		const [team, setTeam] = useState('');
		const [past, setPast] = useState(false);
		const d = s.data;
		const page = (body) => h(Page, { eyebrow: d && d.season ? sprintf(__('Seizoen %s', 'online-basketball-coach'), d.season.name) : null, title: __('Trainingen', 'online-basketball-coach'), actions: d && d.can_plan && h(Btn, { kind: 'primary', onClick: () => setMaking({}) }, __('+ Training', 'online-basketball-coach')) }, body);
		if (s.error) return page(h(ErrorNote, { error: s.error }));
		if (!d) return page(h(Loading));
		const mine = d.teams.filter((t) => t.mine);
		const picked = team ? d.teams.find((t) => t.id === +team) : null;
		const rows = d.items.filter((t) => !team || (t.team && t.team.id === +team));
		const coming = rows.filter((t) => t.date >= d.today);
		const done = rows.filter((t) => t.date < d.today).reverse();
		const nextRow = (t) => {
			const sl = t.next[0];
			const have = sl && d.items.find((x) => x.team && x.team.id === t.id && x.date === sl.date);
			return h('li', { key: t.id, className: 'obc-list__row' },
				h('span', { className: 'obc-evlist__main' },
					h('strong', null, t.name),
					h('span', { className: 'obc-muted obc-small' }, sl ? trCap(trDate(sl.date)) + ' · ' + sl.start_time + '–' + sl.end_time : __('Geen trainingstijden in het rooster', 'online-basketball-coach'))),
				have ? h('a', { className: 'obc-btn obc-btn--secondary obc-btn--sm', href: '#/trainingen/' + have.id }, __('Openen', 'online-basketball-coach'))
					: h(Btn, { size: 'sm', kind: 'primary', onClick: () => setMaking({ team: t.id, date: sl ? sl.date : null }) }, __('Training maken', 'online-basketball-coach')));
		};
		return page(h('div', { className: 'obc-stack' },
			mine.length > 0 && h(Card, { title: __('Volgende training', 'online-basketball-coach'), pad: false }, h('ul', { className: 'obc-list obc-evlist' }, mine.map(nextRow))),
			!d.teams.length && h(Empty, null, __('Je bent in dit seizoen nog niet als trainer aan een team gekoppeld.', 'online-basketball-coach')),
			d.teams.length > 1 && h('div', { className: 'obc-filters' },
				h('select', { className: 'obc-input', value: team, onChange: (e) => setTeam(e.target.value), 'aria-label': __('Team', 'online-basketball-coach') }, h('option', { value: '' }, __('Alle teams', 'online-basketball-coach')), d.teams.map((t) => h('option', { key: t.id, value: t.id }, t.name + (t.mine ? ' · ' + __('mijn team', 'online-basketball-coach') : ''))))),
			d.teams.length > 0 && !d.can_plan && !picked && h(Alert, { tone: 'info' }, __('Je hebt in dit seizoen nog geen team. Maak een team aan onder Teams om trainingen te plannen.', 'online-basketball-coach')),
			picked && (picked.mine
				? h('div', null, h(Btn, { kind: 'primary', onClick: () => setMaking({ team: picked.id }) }, sprintf(__('Training maken voor %s', 'online-basketball-coach'), picked.name)))
				: h(Alert, { tone: 'info' }, sprintf(__('Je bent geen trainer van %s.', 'online-basketball-coach'), picked.name))),
			d.teams.length > 0 && h(Card, { title: picked ? sprintf(__('Komend · %s', 'online-basketball-coach'), picked.name) : __('Komend', 'online-basketball-coach'), pad: false }, h(TrainingRows, { items: coming, empty: picked ? sprintf(__('Nog geen trainingen gepland voor %s.', 'online-basketball-coach'), picked.name) : d.can_plan ? __('Nog geen trainingen gepland. Maak er een met + Training.', 'online-basketball-coach') : __('Nog geen trainingen gepland.', 'online-basketball-coach') })),
			done.length > 0 && h(Card, { title: sprintf(__('Geweest (%d)', 'online-basketball-coach'), done.length), pad: false, aside: h(Btn, { size: 'sm', kind: 'ghost', onClick: () => setPast(!past) }, past ? __('Verbergen', 'online-basketball-coach') : __('Tonen', 'online-basketball-coach')) }, past && h(TrainingRows, { items: done })),
			d.can_plan && h(Card, { title: __('Mijn sjablonen', 'online-basketball-coach'), pad: false },
				d.templates.length ? h('ul', { className: 'obc-list obc-evlist' }, d.templates.map((t) => h('li', { key: t.id, className: 'obc-list__row' },
					h('span', { className: 'obc-evlist__main' }, h('a', { href: '#/trainingen/' + t.id, className: 'obc-strong-link' }, t.title), h('span', { className: 'obc-muted obc-small' }, [t.minutes > 0 && sprintf(__('%d min', 'online-basketball-coach'), t.minutes), plural(t.exercises, __('%d onderdeel', 'online-basketball-coach'), __('%d onderdelen', 'online-basketball-coach'))].filter(Boolean).join(' · '))),
					h(Btn, { size: 'sm', onClick: () => setMaking({ from: t.id }) }, __('Gebruiken', 'online-basketball-coach')))))
					: h('div', { className: 'obc-card__body' }, h('p', { className: 'obc-muted', style: { margin: 0 } }, __('Een vaste opbouw bewaar je vanuit een training met Kopiëren → Als sjabloon.', 'online-basketball-coach')))),
			making && h(TrainingNew, { ctx, teams: d.teams, templates: d.templates, locations: d.locations || [], init: making, onClose: () => setMaking(null) })));
	}

	/** Exercises from the bank for one block; the week's skills first. Several can be added before closing. */
	function TrainingPicker({ ctx, d, week, block, onAdd, onClose }) {
		const [q, setQ] = useState('');
		const [phase, setPhase] = useState('');
		const [skill, setSkill] = useState('');
		const [view, setView] = useState(null);
		const [added, setAdded] = useState([]);
		const wanted = week ? week.items.map((i) => i.skill_id) : [];
		const term = q.trim().toLowerCase();
		const rows = d.items.filter((x) => (!term || (x.title + ' ' + exPlain(x.goal)).toLowerCase().indexOf(term) >= 0) && (!phase || x.phase === phase) && (!skill || x.skill_ids.indexOf(+skill) >= 0));
		const fits = (x) => x.skill_ids.some((id) => wanted.indexOf(id) >= 0);
		const sorted = rows.filter(fits).concat(rows.filter((x) => !fits(x)));
		const cur = view && d.items.find((x) => x.id === view);
		if (cur) return h(ExerciseView, { ctx, d, item: cur, onClose: () => setView(null) });
		const sel = (value, onChange, label, opts) => h('select', { className: 'obc-input', value, onChange: (e) => onChange(e.target.value), 'aria-label': label, style: { width: 'auto', maxWidth: '220px' } }, h('option', { value: '' }, label), opts);
		return h(Dialog, { title: sprintf(__('Oefening toevoegen aan %s', 'online-basketball-coach'), block), onClose,
			foot: h(Fragment, null, added.length > 0 && h('span', { className: 'obc-small obc-muted' }, plural(added.length, __('%d oefening toegevoegd', 'online-basketball-coach'), __('%d oefeningen toegevoegd', 'online-basketball-coach'))), h('span', { style: { flex: 1 } }), h(Btn, { kind: 'primary', onClick: onClose }, __('Klaar', 'online-basketball-coach'))) },
			h('div', { className: 'obc-dialog__body obc-dialog__body--single' }, h('div', { className: 'obc-stack' },
				h('div', { className: 'obc-inline', style: { flexWrap: 'wrap', gap: '8px' } },
					h('input', { className: 'obc-input', type: 'search', value: q, autoFocus: true, placeholder: __('Zoeken', 'online-basketball-coach'), 'aria-label': __('Zoeken', 'online-basketball-coach'), onChange: (e) => setQ(e.target.value), style: { width: '200px' } }),
					sel(phase, setPhase, __('Alle spelmomenten', 'online-basketball-coach'), d.phases.map((p) => h('option', { key: p.key, value: p.key }, p.name))),
					sel(skill, setSkill, __('Alle vaardigheden', 'online-basketball-coach'), d.skills.map((x) => h('option', { key: x.id, value: x.id }, x.title)))),
				wanted.length > 0 && h('p', { className: 'obc-hint', style: { margin: 0 } }, __('Oefeningen bij de vaardigheden van deze week staan bovenaan.', 'online-basketball-coach')),
				!d.items.length ? h(Empty, null, __('De oefeningenbank is nog leeg.', 'online-basketball-coach')) : !sorted.length ? h(Empty, null, __('Geen oefeningen met dit filter.', 'online-basketball-coach')) :
					h('ul', { className: 'obc-list', style: { margin: 0, padding: 0, border: '1px solid var(--obc-line)', borderRadius: 'var(--obc-radius)', overflow: 'hidden' } }, sorted.map((x) => h('li', { key: x.id, style: { display: 'flex', gap: '12px', alignItems: 'center', padding: '10px 14px', borderBottom: '1px solid var(--obc-tint)', background: fits(x) ? 'var(--obc-accent-soft)' : 'transparent' } },
						h('span', { style: { flex: 1, minWidth: 0, display: 'flex', flexDirection: 'column', gap: '4px' } },
							h('button', { type: 'button', className: 'obc-linkbtn', onClick: () => setView(x.id), style: { fontWeight: 700, textAlign: 'left', fontSize: '14px', color: 'var(--obc-ink)' } }, x.title),
							x.goal && h('span', { className: 'obc-muted obc-small' }, exPlain(x.goal)),
							h('span', { style: { display: 'flex', gap: '6px', flexWrap: 'wrap', alignItems: 'center' } }, phasePill(d, x.phase), exSkills(d, x).map((sk) => skillChip(sk)))),
						h(Btn, { size: 'sm', kind: added.indexOf(x.id) >= 0 ? 'secondary' : 'primary', onClick: () => { onAdd(x.id); setAdded(added.concat([x.id])); } }, added.indexOf(x.id) >= 0 ? __('Nog een keer', 'online-basketball-coach') : __('Toevoegen', 'online-basketball-coach'))))))));
	}

	/** After the training: mark as given, tick off this week's skills and confirm the learning goals of the leerlijn. */
	function TrainingGiven({ ctx, t, week, covered, onClose, onDone }) {
		const items = week ? week.items : [];
		const L = t.lrn;
		const [on, setOn] = useState(items.filter((i) => !i.done && covered.indexOf(i.skill_id) >= 0).map((i) => i.id));
		const [goals, setGoals] = useState(L ? L.found.map((g) => g.goal) : []);
		const [added, setAdded] = useState([]);
		const [submit, busy, error] = useSubmit(() => api(ctx.base + '/trainings/' + t.id + '/given', { method: 'POST', data: Object.assign({ given: true, item_ids: on }, L ? { goals: goals.filter((c) => added.indexOf(c) < 0), manual: added.filter((c) => goals.indexOf(c) >= 0) } : {}) }), onDone);
		const flip = (c, yes) => setGoals(yes ? goals.concat([c]) : goals.filter((x) => x !== c));
		const goalRow = (g, own) => h('label', { key: g.goal, className: 'obc-check', style: { display: 'flex', alignItems: 'flex-start', gap: '10px', minHeight: '40px', padding: '4px 0' } },
			h('input', { type: 'checkbox', checked: goals.indexOf(g.goal) >= 0, onChange: (e) => flip(g.goal, e.target.checked), style: { width: '20px', height: '20px', marginTop: '2px', accentColor: 'var(--obc-ok)' } }),
			g.phase && lrnDot(g.phase, 20),
			h('span', { style: { flex: 1, display: 'flex', flexDirection: 'column', gap: '2px' } }, h('strong', { style: { fontSize: '14.5px' } }, g.name),
				h('span', { className: 'obc-muted obc-small' }, own ? __('zelf toegevoegd', 'online-basketball-coach') : sprintf(__('uit: %s', 'online-basketball-coach'), g.parts.join(', ')))));
		const extra = L ? L.goals.filter((g) => added.indexOf(g.goal) >= 0) : [];
		const rest = L ? L.goals.filter((g) => added.indexOf(g.goal) < 0 && !L.found.some((x) => x.goal === g.goal)) : [];
		return h(Dialog, { title: __('Training gegeven', 'online-basketball-coach'), narrow: true, onClose,
			foot: h(Fragment, null, h('span', { style: { flex: 1 } }), h(Btn, { kind: 'ghost', onClick: onClose }, __('Annuleren', 'online-basketball-coach')), h(Btn, { kind: 'primary', disabled: busy, onClick: submit }, busy ? __('Bezig…', 'online-basketball-coach') : __('Opslaan', 'online-basketball-coach'))) },
			h('div', { className: 'obc-dialog__body obc-dialog__body--single' }, h('div', { className: 'obc-stack' },
				h(ErrorNote, { error }),
				L && h('div', { style: { display: 'flex', flexDirection: 'column', gap: '6px' } },
					h('span', { className: 'obc-dialog__label' }, sprintf(__('Leerdoelen voor %s', 'online-basketball-coach'), L.age)),
					h('p', { style: { margin: 0 } }, L.found.length ? __('Deze leerdoelen herkennen we uit je oefeningen. Vink uit wat je niet hebt gedaan.', 'online-basketball-coach') : __('In de oefeningen van deze training herkennen we geen leerdoel. Kies zelf wat je hebt getraind.', 'online-basketball-coach')),
					L.found.map((g) => goalRow(g, false)),
					extra.map((g) => goalRow(g, true)),
					L.none.length > 0 && h('span', { className: 'obc-muted obc-small' }, sprintf(__('Zonder leerdoel: %s', 'online-basketball-coach'), L.none.join(', '))),
					rest.length > 0 && h('select', { className: 'obc-input', value: '', onChange: (e) => { const c = e.target.value; if (c) { setAdded(added.concat([c])); setGoals(goals.concat([c])); } }, 'aria-label': __('Leerdoel toevoegen', 'online-basketball-coach'), style: { borderStyle: 'dashed', color: 'var(--obc-muted)', fontWeight: 600, fontSize: '13px' } },
						h('option', { value: '' }, __('+ Ander leerdoel toevoegen', 'online-basketball-coach')), rest.map((g) => h('option', { key: g.goal, value: g.goal }, g.name + ' · ' + LRN_PH[g.phase])))),
				items.length ? h(Fragment, null,
					L && h('span', { className: 'obc-dialog__label' }, __('Vaardigheden van het planbord', 'online-basketball-coach')),
					h('p', { style: { margin: 0 } }, __('Welke vaardigheden van het planbord heb je behandeld? Die staan daarna als behandeld bij het team.', 'online-basketball-coach')),
					h('div', { style: { display: 'flex', flexDirection: 'column', gap: '4px' } }, items.map((i) => h('label', { key: i.id, className: 'obc-check', style: { display: 'flex', alignItems: 'center', gap: '10px', minHeight: '40px' } },
						h('input', { type: 'checkbox', checked: !!i.done || on.indexOf(i.id) >= 0, disabled: !!i.done, onChange: (e) => setOn(e.target.checked ? on.concat([i.id]) : on.filter((x) => x !== i.id)), style: { width: '20px', height: '20px', accentColor: 'var(--obc-ok)' } }),
						spDot(i.type), h('span', { style: { flex: 1 } }, i.title),
						i.done ? h('span', { className: 'obc-muted obc-small' }, __('al behandeld', 'online-basketball-coach')) : covered.indexOf(i.skill_id) >= 0 && h('span', { className: 'obc-muted obc-small' }, __('in deze training', 'online-basketball-coach'))))))
					: !L && h('p', { className: 'obc-muted', style: { margin: 0 } }, __('Voor deze week staan geen vaardigheden op het planbord. De training wordt als gegeven gemarkeerd.', 'online-basketball-coach')))));
	}

	/** Copy to another date or team, or keep as a personal template. */
	function TrainingCopy({ ctx, t, teams, onClose }) {
		const tid = (t.team && teams.some((x) => x.id === t.team.id) ? t.team.id : (teams[0] || {}).id) || '';
		const first = (id) => ((teams.find((x) => x.id === +id) || {}).next || []).filter((x) => x.date !== t.date)[0] || { date: '', start_time: '', end_time: '' };
		const [f, setF] = useState(Object.assign({ mode: t.template || !teams.length ? 'template' : 'date', team: tid, title: t.title || '' }, first(tid)));
		const set = (patch) => setF(Object.assign({}, f, patch));
		const team = teams.find((x) => x.id === +f.team);
		const [submit, busy, error] = useSubmit(() => api(ctx.base + '/trainings/' + t.id + '/copy', { method: 'POST', data: f.mode === 'template' ? { template: true, title: f.title } : { team_id: +f.team, date: f.date, start_time: f.start_time, end_time: f.end_time } }), (r) => { onClose(); go('trainingen/' + r.item_id); });
		return h(Dialog, { title: __('Training kopiëren', 'online-basketball-coach'), narrow: true, onClose,
			foot: h(Fragment, null, h('span', { style: { flex: 1 } }), h(Btn, { kind: 'ghost', onClick: onClose }, __('Annuleren', 'online-basketball-coach')), h(Btn, { kind: 'primary', disabled: busy || (f.mode === 'template' ? !f.title.trim() : !f.team || !f.date), onClick: submit }, busy ? __('Bezig…', 'online-basketball-coach') : __('Kopiëren', 'online-basketball-coach'))) },
			h('div', { className: 'obc-dialog__body obc-dialog__body--single' }, h('div', { className: 'obc-stack' },
				h(ErrorNote, { error }),
				!t.template && teams.length > 0 && h('div', { className: 'obc-seg', role: 'radiogroup', 'aria-label': __('Kopiëren naar', 'online-basketball-coach') }, [['date', __('Andere datum of team', 'online-basketball-coach')], ['template', __('Als sjabloon', 'online-basketball-coach')]].map(([k, label]) => h('button', { key: k, type: 'button', role: 'radio', 'aria-checked': f.mode === k, className: cx('obc-seg__btn', f.mode === k && 'is-active'), onClick: () => set({ mode: k }) }, label))),
				f.mode === 'template' ? h(Fragment, null,
					h(Field, { label: __('Naam van het sjabloon', 'online-basketball-coach') }, h('input', { className: 'obc-input', maxLength: 160, value: f.title, autoFocus: true, onChange: (e) => set({ title: e.target.value }), placeholder: __('Bijvoorbeeld: Standaardtraining U14', 'online-basketball-coach') })),
					h('p', { className: 'obc-hint', style: { margin: 0 } }, __('Een sjabloon is van jou. Je kiest het bij een nieuwe training onder Opbouw.', 'online-basketball-coach')))
					: h(Fragment, null,
						h(Field, { label: __('Team', 'online-basketball-coach') }, h('select', { className: 'obc-input', value: f.team, onChange: (e) => set(Object.assign({ team: e.target.value }, first(e.target.value))) }, teams.map((x) => h('option', { key: x.id, value: x.id }, x.name)))),
						team && team.next.length > 0 && h('div', { style: { display: 'flex', gap: '6px', flexWrap: 'wrap' } }, team.next.map((x) => h('button', { key: x.date + x.start_time, type: 'button', onClick: () => set({ date: x.date, start_time: x.start_time, end_time: x.end_time }), style: spPill(f.date === x.date && f.start_time === x.start_time) }, trDate(x.date) + ' ' + x.start_time))),
						h('div', { style: { display: 'grid', gridTemplateColumns: 'minmax(0, 2fr) minmax(0, 1fr) minmax(0, 1fr)', gap: '10px' } },
							h(Field, { label: __('Datum', 'online-basketball-coach') }, h('input', { className: 'obc-input', type: 'date', value: f.date, onChange: (e) => set({ date: e.target.value }) })),
							h(Field, { label: __('Van', 'online-basketball-coach') }, h('input', { className: 'obc-input', type: 'time', value: f.start_time, onChange: (e) => set({ start_time: e.target.value }) })),
							h(Field, { label: __('Tot', 'online-basketball-coach') }, h('input', { className: 'obc-input', type: 'time', value: f.end_time, onChange: (e) => set({ end_time: e.target.value }) })))))));
	}

	/** Print view of a training: blocks, times, exercises with goal, description and diagrams; club logo. */
	/**
	 * Training on A4 (browser print → pdf): the title over the full width, an overview of the times, then every block with
	 * its parts. Text and drawing side by side, so a part fits on a page. No skill or tag chips.
	 */
	function TrainingPrint({ ctx, t, f, week, exd, locName, onClose }) {
		useEffect(() => {
			const key = (e) => { if (e.key === 'Escape') onClose(); };
			document.addEventListener('keydown', key);
			return () => { document.removeEventListener('keydown', key); document.body.classList.remove('obc-print-ex'); };
		}, []);
		const doPrint = () => printPage({ club: ctx.club });
		const hhmm = (m) => String(Math.floor(m / 60) % 24).padStart(2, '0') + ':' + String(m % 60).padStart(2, '0');
		let clock = f.start_time ? trSpan('00:00', f.start_time) : null;
		const plan = f.blocks.map((b) => { const len = trLen(b), from = clock; if (clock != null) clock += len; return { b, len, from, to: clock }; });
		const total = plan.reduce((n, p) => n + p.len, 0);
		const exOf = (it) => (it.exercise_id && exd ? exd.items.find((e) => e.id === it.exercise_id) : null);
		const nameOf = (it) => { const x = exOf(it); return x ? x.title : it.title || __('Verwijderde oefening', 'online-basketball-coach'); };
		const range = (p) => (p.from != null && p.len > 0 ? hhmm(p.from) + '–' + hhmm(p.to) : p.from != null ? hhmm(p.from) : '');
		const text = (label, html) => (exPlain(html) ? h('div', { className: 'obc-trprint__txt' }, h('span', { className: 'obc-trprint__lbl' }, label), h('div', { className: 'obc-wiki', dangerouslySetInnerHTML: { __html: exHtml(html) } })) : null);
		let n = 0;
		const item = (it, ii) => {
			const x = exOf(it);
			const dgs = x ? (exd.diagrams ? x.diagrams : []) : it.diagrams || [];
			n += 1;
			const shown = dgs.slice(0, 3);
			// One drawing beside the text; two or three in a row under it, so a part stays about half a page.
			return h('article', { key: ii, className: cx('obc-trprint__item', shown.length === 1 && 'obc-trprint__item--media', shown.length > 1 && 'obc-trprint__item--row' + shown.length) },
				h('div', { className: 'obc-trprint__ititle' }, h('span', { className: 'obc-trprint__no' }, n), h('h3', null, nameOf(it)), +it.minutes > 0 && h('span', { className: 'obc-trprint__min' }, sprintf(__('%d min', 'online-basketball-coach'), +it.minutes))),
				h('div', { className: 'obc-trprint__ibody' },
					h('div', { className: 'obc-trprint__text' },
						it.note && h('p', { className: 'obc-trprint__note' }, it.note),
						x ? h(Fragment, null,
							text(__('Wedstrijdsituatie', 'online-basketball-coach'), x.situation),
							text(__('Doel', 'online-basketball-coach'), x.goal),
							text(__('Uitvoering', 'online-basketball-coach'), exHow(x)),
							text(__('Coachingspunten', 'online-basketball-coach'), x.coaching),
							text(__('Decision-making accent', 'online-basketball-coach'), x.question),
							text(__('Makkelijker en moeilijker', 'online-basketball-coach'), exVar(x)))
							: it.text && h('p', { className: 'obc-trprint__plain' }, plainLinks(it.text))),
					shown.length > 0 && h('div', { className: 'obc-trprint__media' }, h(DiagramGrid, { list: shown }))));
		};
		const notes = !t.template ? [['announcements', __('Mededelingen', 'online-basketball-coach')], ['absent', __('Afwezig', 'online-basketball-coach')], ['focus', __('Aandachtspunten', 'online-basketball-coach')]].filter(([k]) => f.notes && f.notes[k] && f.notes[k].trim()) : [];
		const meta = [t.team && t.team.name, !t.template && trCap(trDate(f.date, true)), trTime(f), !t.template && locName, total > 0 && sprintf(__('%d minuten', 'online-basketball-coach'), total)].filter(Boolean);
		return h('div', { className: 'obc-exprint' },
			h('div', { className: 'obc-exprint__bar' }, h('strong', { style: { flex: 1 } }, __('Afdrukvoorbeeld (A4)', 'online-basketball-coach')), h(Btn, { onClick: onClose }, __('Sluiten', 'online-basketball-coach')), h(Btn, { kind: 'primary', onClick: doPrint }, __('Afdrukken of PDF opslaan', 'online-basketball-coach'))),
			h('article', { className: 'obc-exprint__sheet obc-trprint' },
				h('header', { className: 'obc-trprint__head' },
					h('div', { className: 'obc-trprint__club' }, ctx.club.logo_url && h('img', { src: ctx.club.logo_url, alt: '' }), h('span', null, ctx.club.name), h('span', { className: 'obc-trprint__kind' }, t.template ? __('Sjabloon', 'online-basketball-coach') : __('Training', 'online-basketball-coach'))),
					h('h1', null, t.template ? f.title : f.title || (t.team ? t.team.name : __('Training', 'online-basketball-coach'))),
					meta.length > 0 && h('p', { className: 'obc-trprint__meta' }, meta.join('  ·  ')),
					week && week.block && h('p', { className: 'obc-trprint__week' }, [sprintf(__('Week %1$d · blok %2$d', 'online-basketball-coach'), week.week.week, week.block.no), week.block.theme].filter(Boolean).join(' · '))),
				notes.length > 0 && h('div', { className: 'obc-trprint__notes' }, notes.map(([k, l]) => h('section', { key: k }, h('h2', null, l), h('p', null, f.notes[k])))),
				h('section', { className: 'obc-trprint__plan', 'aria-label': __('Schema', 'online-basketball-coach') },
					h('h2', null, __('Schema', 'online-basketball-coach')),
					h('table', null, h('tbody', null, plan.map((p, bi) => h(Fragment, { key: bi },
						h('tr', { className: 'obc-trprint__planblock' }, h('td', { className: 'obc-trprint__time' }, range(p)), h('td', null, p.b.name), h('td', { className: 'obc-trprint__mins' }, p.len > 0 ? sprintf(__('%d min', 'online-basketball-coach'), p.len) : '')),
						p.b.items.map((it, ii) => h('tr', { key: ii }, h('td', null), h('td', { className: 'obc-trprint__planitem' }, nameOf(it)), h('td', { className: 'obc-trprint__mins' }, +it.minutes > 0 ? sprintf(__('%d min', 'online-basketball-coach'), +it.minutes) : '')))))))),
				plan.map((p, bi) => h('section', { key: bi, className: 'obc-trprint__block' },
					h('h2', { className: 'obc-trprint__bhead' }, h('span', { className: 'obc-trprint__time' }, range(p)), h('span', { className: 'obc-trprint__bname' }, p.b.name), p.len > 0 && h('span', { className: 'obc-trprint__mins' }, sprintf(__('%d min', 'online-basketball-coach'), p.len))),
					p.b.items.length ? p.b.items.map(item) : h('p', { className: 'obc-trprint__empty' }, __('Geen onderdelen.', 'online-basketball-coach'))))));
	}

	/** Read-only "zaalversie": large type, times per block, tick off as you go, screen stays on. Default on phone and tablet. */
	function TrainingCourt({ ctx, t, f, week, exd, locName, prev, dirty, busy, onSave, onEdit, onGiven }) {
		const key = 'obc_court_' + t.id;
		const [done, setDone] = useState(() => { try { return JSON.parse(window.localStorage.getItem(key) || '[]'); } catch (e) { return []; } });
		const [open, setOpen] = useState({});
		const [now, setNow] = useState(() => new Date());
		const [awake, setAwake] = useState(false);
		const lock = useRef(null);
		useEffect(() => { const i = window.setInterval(() => setNow(new Date()), 30000); return () => window.clearInterval(i); }, []);
		useEffect(() => { try { window.localStorage.setItem(key, JSON.stringify(done)); } catch (e) { /* private mode */ } }, [done]);
		const canWake = typeof navigator !== 'undefined' && navigator.wakeLock && navigator.wakeLock.request;
		const wake = (on) => {
			if (!canWake) return;
			if (!on) { if (lock.current) lock.current.release().catch(() => {}); lock.current = null; setAwake(false); return; }
			navigator.wakeLock.request('screen').then((l) => { lock.current = l; setAwake(true); l.addEventListener('release', () => { if (lock.current === l) setAwake(false); }); }, () => setAwake(false));
		};
		useEffect(() => {
			wake(true);
			const vis = () => { if (document.visibilityState === 'visible' && lock.current === null) wake(true); };
			document.addEventListener('visibilitychange', vis);
			document.body.classList.add('obc-court-open');
			return () => { document.removeEventListener('visibilitychange', vis); document.body.classList.remove('obc-court-open'); if (lock.current) lock.current.release().catch(() => {}); };
		}, []);
		const toMin = (s) => +s.slice(0, 2) * 60 + +s.slice(3, 5);
		const clockOf = (m) => String(Math.floor(m / 60) % 24).padStart(2, '0') + ':' + String(m % 60).padStart(2, '0');
		const today = !t.template && f.date === new Date(now.getTime() - now.getTimezoneOffset() * 60000).toISOString().slice(0, 10);
		const nowMin = now.getHours() * 60 + now.getMinutes();
		let clock = f.start_time ? toMin(f.start_time) : null;
		const slots = f.blocks.map((b) => {
			const from = clock; const len = +b.minutes || b.items.reduce((n, it) => n + (+it.minutes || 0), 0);
			if (clock != null) clock += len;
			return { from, to: clock, len };
		});
		const live = today ? slots.findIndex((s) => s.from != null && s.len > 0 && nowMin >= s.from && nowMin < s.to) : -1;
		const idOf = (bi, ii) => bi + '.' + ii;
		const all = [].concat(...f.blocks.map((b, bi) => b.items.map((_, ii) => idOf(bi, ii))));
		const toggle = (k) => setDone(done.indexOf(k) >= 0 ? done.filter((x) => x !== k) : done.concat([k]));
		const notes = (f.notes || {});
		const prepRows = [['announcements', __('Mededelingen', 'online-basketball-coach')], ['absent', __('Afwezig', 'online-basketball-coach')], ['focus', __('Aandachtspunten', 'online-basketball-coach')]].filter(([k]) => notes[k] && notes[k].trim());
		const exOf = (it) => (it.exercise_id && exd ? exd.items.find((e) => e.id === it.exercise_id) : null);
		const total = slots.reduce((n, s) => n + s.len, 0);
		const item = (it, bi, ii) => {
			const k = idOf(bi, ii);
			const x = exOf(it);
			const isDone = done.indexOf(k) >= 0;
			const dgs = x ? (exd && exd.diagrams ? x.diagrams || [] : []) : it.diagrams || [];
			const more = x ? [exPlain(exHow(x)), exPlain(x.question), exPlain(x.coaching), exPlain(exVar(x))].some(Boolean) || dgs.length : (it.text || dgs.length);
			const isOpen = open[k] != null ? open[k] : false;
			// A video from the videowall: straight to the video (from the chosen moment), without opening the explanation.
			const vid = !x && /^Video(?: vanaf ([\d:]+))?: (https:\/\/(?:youtu\.be|(?:www\.)?youtube\.com|vimeo\.com)\S*)/.exec(it.text || '');
			return h('li', { key: k, className: cx('obc-court__item', isDone && 'is-done') },
				h('button', { type: 'button', className: 'obc-court__tick', 'aria-pressed': isDone, 'aria-label': isDone ? __('Niet afgevinkt', 'online-basketball-coach') : __('Afvinken', 'online-basketball-coach'), onClick: () => toggle(k) }, isDone ? '✓' : ''),
				h('div', { className: 'obc-court__body' },
					h('div', { className: 'obc-court__line' },
						h('strong', { className: 'obc-court__name' }, x ? x.title : it.title || (it.exercise_id ? __('Verwijderde oefening', 'online-basketball-coach') : __('Onderdeel', 'online-basketball-coach'))),
						+it.minutes > 0 && h('span', { className: 'obc-court__min' }, sprintf(__('%d min', 'online-basketball-coach'), +it.minutes))),
					it.note && h('p', { className: 'obc-court__note' }, it.note),
					vid && h('a', { className: 'obc-court__more', href: vid[2], target: '_blank', rel: 'noopener noreferrer', style: { display: 'inline-block', marginRight: '8px' } }, '▶ ' + (vid[1] ? sprintf(__('Video bekijken vanaf %s', 'online-basketball-coach'), vid[1]) : __('Video bekijken', 'online-basketball-coach'))),
					x && exPlain(x.goal) && h('p', { className: 'obc-court__goal' }, exPlain(x.goal)),
					more ? h('button', { type: 'button', className: 'obc-court__more', 'aria-expanded': isOpen, onClick: () => setOpen(Object.assign({}, open, { [k]: !isOpen })) }, isOpen ? __('Minder', 'online-basketball-coach') : dgs.length ? sprintf(__('Uitleg en %s', 'online-basketball-coach'), plural(dgs.length, __('%d diagram', 'online-basketball-coach'), __('%d diagrammen', 'online-basketball-coach'))) : __('Uitleg', 'online-basketball-coach')) : null,
					isOpen && h('div', { className: 'obc-court__detail' },
						x && exPlain(exHow(x)) && h('div', { className: 'obc-wiki', dangerouslySetInnerHTML: { __html: readHtml(exHow(x)) } }),
						!x && it.text && h('p', { style: { whiteSpace: 'pre-wrap', margin: 0 } }, plainLinks(it.text)),
						x && exPlain(x.coaching) && h('div', null, h('strong', null, __('Coachingspunten', 'online-basketball-coach')), h('div', { className: 'obc-wiki', dangerouslySetInnerHTML: { __html: exHtml(x.coaching) } })),
						x && exPlain(x.question) && h('p', { className: 'obc-court__ask' }, h('strong', null, __('Coachvraag: ', 'online-basketball-coach')), exPlain(x.question)),
						x && exPlain(exVar(x)) && h('div', null, h('strong', null, __('Makkelijker en moeilijker', 'online-basketball-coach')), h('div', { className: 'obc-wiki', dangerouslySetInnerHTML: { __html: exVar(x) } })),
						dgs.length > 0 && h('div', { className: 'obc-court__diagrams' }, h(DiagramGrid, { list: dgs, zoomable: true })))));
		};
		const title = t.template ? f.title : trCap(trDate(f.date, true));
		return h('div', { className: 'obc-court', role: 'dialog', 'aria-label': __('Zaalversie', 'online-basketball-coach') },
			h('header', { className: 'obc-court__bar' },
				h('a', { href: '#/trainingen', className: 'obc-court__back', 'aria-label': __('Naar trainingen', 'online-basketball-coach') }, '‹'),
				h('div', { className: 'obc-court__titles' },
					h('strong', null, h('span', { className: 'is-long' }, title), h('span', { className: 'is-short' }, t.template ? title : trCap(trDate(f.date)) + (f.start_time ? ' · ' + f.start_time : ''))),
					h('span', null, [t.team && t.team.name, trTime(f), locName].filter(Boolean).join(' · '))),
				h('span', { className: 'obc-court__count' }, sprintf(__('%1$d/%2$d', 'online-basketball-coach'), done.filter((k) => all.indexOf(k) >= 0).length, all.length)),
				t.can_edit && h(Btn, { size: 'sm', onClick: () => onEdit('program') }, __('Bewerken', 'online-basketball-coach'))),
			h('main', { className: 'obc-court__main' },
				dirty && h(Alert, { tone: 'warn' }, __('Je hebt wijzigingen die nog niet zijn opgeslagen. ', 'online-basketball-coach'), h(Btn, { size: 'sm', kind: 'primary', disabled: busy, onClick: onSave }, busy ? __('Opslaan…', 'online-basketball-coach') : __('Nu opslaan', 'online-basketball-coach'))),
				f.title && !t.template && h('h1', { className: 'obc-court__topic' }, f.title),
				week && week.block && h('p', { className: 'obc-court__week' }, [sprintf(__('Week %1$d · blok %2$d', 'online-basketball-coach'), week.week.week, week.block.no), week.block.theme].filter(Boolean).join(' · ')),
				(prepRows.length > 0 || (prev && prev.better)) && h('section', { className: 'obc-court__prep' },
					prepRows.map(([k, l]) => h('div', { key: k }, h('span', { className: 'obc-court__label' }, l), h('p', null, notes[k]))),
					prev && prev.better && !(notes.focus || '').includes(prev.better) && h('div', null, h('span', { className: 'obc-court__label' }, __('Kon beter vorige keer', 'online-basketball-coach')), h('p', null, prev.better))),
				f.blocks.map((b, bi) => {
					const sl = slots[bi];
					const left = b.items.filter((_, ii) => done.indexOf(idOf(bi, ii)) < 0).length;
					return h('section', { key: bi, className: cx('obc-court__block', bi === live && 'is-live', b.items.length > 0 && !left && 'is-done') },
						h('header', { className: 'obc-court__bhead' },
							h('span', { className: 'obc-court__time' }, sl.from != null ? clockOf(sl.from) : bi + 1),
							h('strong', null, b.name || sprintf(__('Blok %d', 'online-basketball-coach'), bi + 1)),
							bi === live && h('span', { className: 'obc-court__now' }, __('Nu', 'online-basketball-coach')),
							sl.len > 0 && h('span', { className: 'obc-court__min' }, sprintf(__('%d min', 'online-basketball-coach'), sl.len))),
						b.items.length ? h('ul', { className: 'obc-court__items' }, b.items.map((it, ii) => item(it, bi, ii)))
							: h('p', { className: 'obc-muted', style: { margin: '0 0 0 16px' } }, __('Geen oefeningen.', 'online-basketball-coach')));
				}),
				h('footer', { className: 'obc-court__foot' },
					h('span', { className: 'obc-muted obc-small' }, [total > 0 && sprintf(__('%d minuten', 'online-basketball-coach'), total), canWake && (awake ? __('Scherm blijft aan', 'online-basketball-coach') : __('Scherm kan uitgaan', 'online-basketball-coach'))].filter(Boolean).join(' · '),
						canWake && h('button', { type: 'button', className: 'obc-linkbtn', style: { marginLeft: '8px' }, onClick: () => wake(!awake) }, awake ? __('Uitzetten', 'online-basketball-coach') : __('Aan houden', 'online-basketball-coach'))),
					done.length > 0 && h(Btn, { size: 'sm', kind: 'ghost', onClick: () => setDone([]) }, __('Vinkjes wissen', 'online-basketball-coach')),
					t.can_edit && !t.template && h('div', { className: 'obc-court__after' },
						t.status !== 'given' && h(Btn, { kind: 'primary', disabled: dirty, onClick: onGiven }, __('Training gegeven', 'online-basketball-coach')),
						h(Btn, { onClick: () => onEdit('reflect') }, __('Reflectie invullen', 'online-basketball-coach'))))));
	}

	function TrainingDetail({ ctx, id, sub }) {
		const [s, , set] = useLoad(() => api(ctx.base + '/trainings/' + id), [ctx.clubId, id]);
		const [ex] = useLoad(() => api(ctx.base + '/exercises'), [ctx.clubId]);
		const [f, setF] = useState(null);
		const [dirty, setDirty] = useState(false);
		const [busy, setBusy] = useState(false);
		const [err, setErr] = useState(null);
		const [pick, setPick] = useState(null);
		const [view, setView] = useState(null);
		const [dlg, setDlg] = useState(null);
		const [tab, setTab] = useState('program');
		const exFull = useFullExercises(ctx, ex.data, (f ? [].concat(...f.blocks.map((b) => b.items.map((it) => it.exercise_id))) : []).concat([view]));
		useEffect(() => { if (s.data) { const t = s.data.item; setF({ title: t.title, date: t.date, start_time: t.start_time || '', end_time: t.end_time || '', location: t.location ? String(t.location.id) : '', notes: Object.assign({}, t.notes || {}), blocks: trPrep(t.blocks) }); setDirty(false); } }, [s.data]);
		useEffect(() => { if (!dirty) return undefined; const warn = (e) => { e.preventDefault(); e.returnValue = ''; }; window.addEventListener('beforeunload', warn); return () => window.removeEventListener('beforeunload', warn); }, [dirty]);
		const back = ['#/trainingen', __('Trainingen', 'online-basketball-coach')];
		if (s.error) return h(Page, { title: __('Training', 'online-basketball-coach'), back }, h(ErrorNote, { error: s.error }));
		if (!s.data || !f) return h(Page, { title: __('Training', 'online-basketball-coach'), back }, h(Loading));
		const t = s.data.item, week = s.data.week, exd = exFull;
		const edit = t.can_edit;
		const change = (patch) => { setF((o) => Object.assign({}, o, patch)); setDirty(true); };
		const blocks = (fn) => { setF((o) => Object.assign({}, o, { blocks: fn(o.blocks) })); setDirty(true); };
		const setBlock = (bi, patch) => blocks((bs) => bs.map((b, i) => (i === bi ? Object.assign({}, b, patch) : b)));
		const setItem = (bi, ii, patch) => blocks((bs) => bs.map((b, i) => (i !== bi ? b : Object.assign({}, b, { items: b.items.map((it, j) => (j === ii ? Object.assign({}, it, patch) : it)) }))));
		const moveItem = (bi, ii, n) => blocks((bs) => {
			const b = bs[bi], j = ii + n;
			if (j >= 0 && j < b.items.length) return bs.map((x, i) => (i === bi ? Object.assign({}, x, { items: trMove(x.items, ii, n) }) : x));
			const to = bi + n; if (to < 0 || to >= bs.length) return bs;
			const it = b.items[ii];
			return bs.map((x, i) => (i === bi ? Object.assign({}, x, { items: x.items.filter((_, k) => k !== ii) }) : i === to ? Object.assign({}, x, { items: n < 0 ? x.items.concat([it]) : [it].concat(x.items) }) : x));
		});
		const save = () => { setBusy(true); return api(ctx.base + '/trainings/' + t.id, { method: 'PATCH', data: Object.assign({ title: f.title, start_time: f.start_time, end_time: f.end_time, blocks: trClean(f.blocks) }, t.template ? {} : { date: f.date, location_id: f.location ? +f.location : 0, notes: f.notes }) }).then((r) => { setBusy(false); setErr(null); set(r); }, (e) => { setBusy(false); setErr(e); }); };
		const undo = () => { setF({ title: t.title, date: t.date, start_time: t.start_time || '', end_time: t.end_time || '', location: t.location ? String(t.location.id) : '', notes: Object.assign({}, t.notes || {}), blocks: trPrep(t.blocks) }); setDirty(false); };
		const setNote = (k, v) => change({ notes: Object.assign({}, f.notes, { [k]: v }) });
		const locs = s.data.locations || [];
		const locName = (f.location && (locs.find((l) => String(l.id) === f.location) || {}).name) || (t.location && String(t.location.id) === f.location ? t.location.name : '');
		const prev = s.data.previous;
		const noteField = (k, label, hint, rows) => edit
			? h(Field, { label, hint }, h('textarea', { className: 'obc-input', rows: rows || 3, maxLength: 4000, value: (f.notes && f.notes[k]) || '', onChange: (e) => setNote(k, e.target.value) }))
			: (f.notes && f.notes[k]) ? h('div', { style: { display: 'flex', flexDirection: 'column', gap: '2px' } }, h('span', { className: 'obc-field__label' }, label), h('span', { style: { whiteSpace: 'pre-wrap', fontSize: '14px' } }, f.notes[k])) : null;
		const prevText = prev && [prev.better, prev.focus].filter(Boolean).join('\n');
		const prepCard = !t.template && h(Card, { title: __('Voor de training', 'online-basketball-coach') },
			h('div', { className: 'obc-stack' },
				noteField('announcements', __('Mededelingen', 'online-basketball-coach'), edit ? __('Wat je de spelers vertelt, bijvoorbeeld over een wedstrijd, kleding of een afwijkende tijd.', 'online-basketball-coach') : null, 2),
				noteField('absent', __('Afwezig', 'online-basketball-coach'), edit ? __('Eén speler per regel, eventueel met reden.', 'online-basketball-coach') : null, 3),
				prev && prevText && h('div', { style: { background: 'var(--obc-tint)', borderRadius: '8px', padding: '10px 12px', display: 'flex', flexDirection: 'column', gap: '6px' } },
					h('span', { className: 'obc-small' }, h('strong', null, __('Vorige training', 'online-basketball-coach')), ' · ', h('a', { href: '#/trainingen/' + prev.id }, trCap(trDate(prev.date)))),
					prev.better && h('span', { className: 'obc-small', style: { whiteSpace: 'pre-wrap' } }, h('strong', null, __('Wat kan beter: ', 'online-basketball-coach')), prev.better),
					prev.focus && h('span', { className: 'obc-small', style: { whiteSpace: 'pre-wrap' } }, h('strong', null, __('Aandachtspunten: ', 'online-basketball-coach')), prev.focus),
					edit && h('div', null, h(Btn, { size: 'sm', onClick: () => setNote('focus', [(f.notes && f.notes.focus) || '', prev.better].filter(Boolean).join('\n')) }, __('Overnemen als aandachtspunt', 'online-basketball-coach')))),
				noteField('focus', __('Aandachtspunten', 'online-basketball-coach'), edit ? __('Waar let je deze training op? Neem over wat de vorige keer beter kon.', 'online-basketball-coach') : null, 3),
				!edit && !['announcements', 'absent', 'focus'].some((k) => f.notes && f.notes[k]) && !(prev && prevText) && h('span', { className: 'obc-muted obc-small' }, __('Niets ingevuld.', 'online-basketball-coach'))));
		const reflectCard = !t.template && h(Card, { title: __('Reflectie', 'online-basketball-coach') },
			h('div', { className: 'obc-stack' },
				edit && h('p', { className: 'obc-hint', style: { margin: 0 } }, t.status === 'given' ? __('Kijk terug op de training. Wat kan beter, zie je bij de volgende training terug.', 'online-basketball-coach') : __('Vul dit in na de training. Wat kan beter, zie je bij de volgende training terug.', 'online-basketball-coach')),
				noteField('learned', __('Wat heb ik geleerd?', 'online-basketball-coach'), null, 2),
				noteField('good', __('Wat ging goed?', 'online-basketball-coach'), null, 2),
				noteField('better', __('Wat kan beter?', 'online-basketball-coach'), null, 2),
				!edit && !['learned', 'good', 'better'].some((k) => f.notes && f.notes[k]) && h('span', { className: 'obc-muted obc-small' }, __('Nog geen reflectie.', 'online-basketball-coach'))));
		const del = () => { if (!window.confirm(t.template ? sprintf(__('Sjabloon "%s" verwijderen?', 'online-basketball-coach'), t.title) : __('Deze training verwijderen?', 'online-basketball-coach'))) return; setDirty(false); api(ctx.base + '/trainings/' + t.id, { method: 'DELETE' }).then(() => go('trainingen'), setErr); };
		const notGiven = () => api(ctx.base + '/trainings/' + t.id + '/given', { method: 'POST', data: { given: false } }).then(set, setErr);
		const total = f.blocks.reduce((n, b) => n + (+b.minutes || 0), 0);
		const span = trSpan(f.start_time, f.end_time);
		// A new length of the training (e.g. 75 instead of 90 minutes) rescales the times of the blocks and parts.
		const setTimes = (patch) => { const nf = Object.assign({}, f, patch); const ns = trSpan(nf.start_time, nf.end_time); change(Object.assign(patch, ns > 0 && ns !== span ? { blocks: trFit(f.blocks, ns) } : {})); };
		const fitNow = () => blocks((bs) => trFit(bs, span));
		const mismatch = edit && span > 0 && f.blocks.some((b) => trLen(b) > 0) && f.blocks.reduce((n, b) => n + trLen(b), 0) !== span;
		const covered = trSkillIds(f.blocks, exd);
		const exOf = (it) => (it.exercise_id && exd ? exd.items.find((e) => e.id === it.exercise_id) : null);
		const tool = (label, onClick, disabled) => h('button', { type: 'button', className: 'obc-iconbtn', 'aria-label': label, title: label, disabled, onClick }, label === __('Omhoog', 'online-basketball-coach') ? '↑' : label === __('Omlaag', 'online-basketball-coach') ? '↓' : '×');
		const itemRow = (it, bi, ii, b) => {
			const x = exOf(it);
			const last = ii === b.items.length - 1 && bi === f.blocks.length - 1;
			return h('li', { key: it._k, className: 'obc-tritem', style: { display: 'flex', gap: '10px', padding: '10px 14px', borderTop: '1px solid var(--obc-tint)', alignItems: 'flex-start' } },
				h('div', { style: { flex: 1, minWidth: 0, display: 'flex', flexDirection: 'column', gap: '6px' } },
					it.exercise_id
						? h('div', { style: { display: 'flex', flexDirection: 'column', gap: '3px' } },
							h('button', { type: 'button', className: 'obc-linkbtn', onClick: () => x && setView(x.id), style: { fontWeight: 700, fontSize: '15px', textAlign: 'left', color: 'var(--obc-ink)' } }, x ? x.title : exd ? __('Verwijderde oefening', 'online-basketball-coach') : '…'),
							x && x.goal && h('span', { className: 'obc-muted obc-small' }, exPlain(x.goal)),
							x && exd && h('span', { style: { display: 'flex', gap: '6px', flexWrap: 'wrap', alignItems: 'center' } }, phasePill(exd, x.phase), exSkills(exd, x).map((sk) => skillChip(sk)), exd.diagrams && x.diagrams.length > 0 && h('span', { className: 'obc-small', style: { color: 'var(--obc-info, #015c8c)', fontWeight: 600 } }, plural(x.diagrams.length, __('%d diagram', 'online-basketball-coach'), __('%d diagrammen', 'online-basketball-coach')))))
						: edit ? h(Fragment, null,
							h('input', { className: 'obc-input', maxLength: 160, value: it.title || '', placeholder: __('Naam, bijvoorbeeld 5 tegen 5', 'online-basketball-coach'), 'aria-label': __('Naam van het onderdeel', 'online-basketball-coach'), onChange: (e) => setItem(bi, ii, { title: e.target.value }), style: { fontWeight: 700 } }),
							h('textarea', { className: 'obc-input', rows: 2, maxLength: 4000, value: it.text || '', placeholder: __('Korte uitleg (optioneel)', 'online-basketball-coach'), 'aria-label': __('Uitleg', 'online-basketball-coach'), onChange: (e) => setItem(bi, ii, { text: e.target.value }) }))
							: h(Fragment, null, h('strong', { style: { fontSize: '15px' } }, it.title), it.text && h('span', { style: { whiteSpace: 'pre-wrap', fontSize: '14px' } }, plainLinks(it.text))),
					!it.exercise_id && (it.diagrams || []).length > 0 && h(DiagramGrid, { list: it.diagrams }),
					edit ? h('input', { className: 'obc-input', maxLength: 500, value: it.note || '', placeholder: __('Notitie, bijvoorbeeld: drie tegen twee in plaats van drie tegen drie', 'online-basketball-coach'), 'aria-label': __('Notitie', 'online-basketball-coach'), onChange: (e) => setItem(bi, ii, { note: e.target.value }), style: { fontSize: '13.5px' } })
						: it.note && h('span', { style: { fontSize: '14px', fontStyle: 'italic' } }, it.note)),
				edit ? h('div', { className: 'obc-tritem__tools', style: { display: 'flex', alignItems: 'center', gap: '2px', flexShrink: 0 } },
					trNum(it.minutes, (v) => setItem(bi, ii, { minutes: v }), __('Minuten', 'online-basketball-coach')), h('span', { className: 'obc-muted obc-small', style: { marginRight: '6px' } }, __('min', 'online-basketball-coach')),
					tool(__('Omhoog', 'online-basketball-coach'), () => moveItem(bi, ii, -1), bi === 0 && ii === 0), tool(__('Omlaag', 'online-basketball-coach'), () => moveItem(bi, ii, 1), last), tool(__('Verwijderen', 'online-basketball-coach'), () => blocks((bs) => bs.map((y, i) => (i === bi ? Object.assign({}, y, { items: y.items.filter((_, k) => k !== ii) }) : y)))))
					: +it.minutes > 0 && h('span', { className: 'obc-muted obc-small', style: { whiteSpace: 'nowrap' } }, sprintf(__('%d min', 'online-basketball-coach'), +it.minutes)));
		};
		const blockCard = (b, bi) => h('section', { key: b._k, className: 'obc-card', style: { overflow: 'hidden' } },
			h('header', { className: 'obc-trblock__head', style: { display: 'flex', gap: '8px', alignItems: 'center', padding: '10px 14px', background: 'var(--obc-tint)' } },
				h('span', { className: 'obc-mono obc-small obc-muted', style: { width: '20px' } }, bi + 1),
				edit ? h('input', { className: 'obc-input obc-trblock__name', maxLength: 60, value: b.name, 'aria-label': __('Naam van het blok', 'online-basketball-coach'), onChange: (e) => setBlock(bi, { name: e.target.value }), style: { flex: 1, minWidth: 0, fontWeight: 700, background: 'var(--obc-surface)' } }) : h('strong', { style: { flex: 1, fontSize: '16px' } }, b.name),
				edit ? h('span', { className: 'obc-trblock__tools' }, trNum(b.minutes, (v) => setBlock(bi, { minutes: v }), __('Minuten', 'online-basketball-coach')), h('span', { className: 'obc-muted obc-small' }, __('min', 'online-basketball-coach')),
					tool(__('Omhoog', 'online-basketball-coach'), () => blocks((bs) => trMove(bs, bi, -1)), bi === 0), tool(__('Omlaag', 'online-basketball-coach'), () => blocks((bs) => trMove(bs, bi, 1)), bi === f.blocks.length - 1),
					tool(__('Verwijderen', 'online-basketball-coach'), () => (!b.items.length || window.confirm(sprintf(__('Blok "%s" met de oefeningen verwijderen?', 'online-basketball-coach'), b.name))) && blocks((bs) => bs.filter((_, i) => i !== bi))))
					: +b.minutes > 0 && h('span', { className: 'obc-mono obc-small' }, sprintf(__('%d min', 'online-basketball-coach'), +b.minutes))),
			b.items.length > 0 ? h('ul', { style: { listStyle: 'none', margin: 0, padding: 0 } }, b.items.map((it, ii) => itemRow(it, bi, ii, b)))
				: !edit && h('p', { className: 'obc-muted obc-small', style: { margin: 0, padding: '10px 14px' } }, __('Geen oefeningen.', 'online-basketball-coach')),
			edit && h('div', { style: { display: 'flex', gap: '8px', flexWrap: 'wrap', padding: '10px 14px', borderTop: '1px solid var(--obc-tint)' } },
				h(Btn, { size: 'sm', disabled: !exd, onClick: () => setPick(bi) }, __('+ Oefening uit de bank', 'online-basketball-coach')),
				h(Btn, { size: 'sm', kind: 'ghost', onClick: () => setBlock(bi, { items: b.items.concat([{ _k: trK(), exercise_id: null, title: '', text: '', note: '', minutes: '' }]) }) }, __('+ Vrij onderdeel', 'online-basketball-coach'))));
		const weekCard = week && h(Card, { title: sprintf(__('Week %d op het planbord', 'online-basketball-coach'), week.week.week) },
			week.block ? h('div', { style: { display: 'flex', flexDirection: 'column', gap: '4px' } },
				h('span', null, h('span', { style: { background: spTone(week.block.no)[0], color: spTone(week.block.no)[1], border: '1px solid ' + spTone(week.block.no)[1], borderRadius: '999px', padding: '2px 9px', fontSize: '12px', fontWeight: 700 } }, week.week.block ? sprintf(__('Blok %1$d · week %2$d', 'online-basketball-coach'), week.block.no, week.week.n) : sprintf(__('Blok %d', 'online-basketball-coach'), week.block.no))),
				week.block.theme && h('strong', { style: { fontFamily: 'var(--obc-display)', fontSize: '19px', lineHeight: 1.2 } }, week.block.theme),
				week.block.focus && h('span', { className: 'obc-small', style: { color: 'var(--obc-ink-2)' } }, week.block.focus)) : null,
			week.week.skip && h('span', { className: 'obc-small obc-muted' }, __('Dit is een vakantieweek.', 'online-basketball-coach')),
			(week.goals || []).length > 0 && h(LrnGoalLinks, { goals: week.goals, age: week.age }),
			t.status === 'given' && t.lrn && t.lrn.chosen && h(LrnTrainedHere, { goals: t.lrn.chosen }),
			week.items.length ? h('ul', { style: { listStyle: 'none', margin: 0, padding: 0, display: 'flex', flexDirection: 'column', gap: '6px' } }, week.items.map((i) => h('li', { key: i.id, style: { display: 'flex', gap: '8px', alignItems: 'center', fontSize: '14px' } },
				spDot(i.type), h('span', { style: { flex: 1 } }, i.title),
				i.done ? h('span', { className: 'obc-small', style: { color: 'var(--obc-ok)' } }, '✓ ' + __('behandeld', 'online-basketball-coach')) : covered.indexOf(i.skill_id) >= 0 ? h('span', { className: 'obc-small', style: { color: 'var(--obc-info, #015c8c)', fontWeight: 600 } }, __('in deze training', 'online-basketball-coach')) : null)))
				: !(week.goals || []).length && h('span', { className: 'obc-muted obc-small' }, __('Geen vaardigheden gepland voor dit blok.', 'online-basketball-coach')));
		const facts = h(Card, { title: t.template ? __('Sjabloon', 'online-basketball-coach') : __('Gegevens', 'online-basketball-coach') },
			edit ? h('div', { className: 'obc-stack' },
				h(Field, { label: t.template ? __('Naam', 'online-basketball-coach') : __('Onderwerp (optioneel)', 'online-basketball-coach') }, h('input', { className: 'obc-input', maxLength: 160, value: f.title, onChange: (e) => change({ title: e.target.value }), placeholder: t.template ? '' : __('Bijvoorbeeld: Help & recover', 'online-basketball-coach') })),
				!t.template && h(Field, { label: __('Datum', 'online-basketball-coach') }, h('input', { className: 'obc-input', type: 'date', value: f.date || '', onChange: (e) => change({ date: e.target.value }) })),
				!t.template && h('div', { style: { display: 'grid', gridTemplateColumns: 'minmax(0, 1fr) minmax(0, 1fr)', gap: '10px' } },
					h(Field, { label: __('Van', 'online-basketball-coach') }, h('input', { className: 'obc-input', type: 'time', value: f.start_time, onChange: (e) => setTimes({ start_time: e.target.value }) })),
					h(Field, { label: __('Tot', 'online-basketball-coach') }, h('input', { className: 'obc-input', type: 'time', value: f.end_time, onChange: (e) => setTimes({ end_time: e.target.value }) }))),
				!t.template && h(Field, { label: __('Locatie', 'online-basketball-coach') }, h('select', { className: 'obc-input', value: f.location, onChange: (e) => change({ location: e.target.value }) },
					h('option', { value: '' }, locs.length ? __('Geen locatie', 'online-basketball-coach') : __('Nog geen locaties (voeg ze toe bij Teams)', 'online-basketball-coach')),
					locs.map((l) => h('option', { key: l.id, value: l.id }, l.name)))))
				: h('div', { className: 'obc-stack', style: { gap: '4px' } }, f.title && h('strong', null, f.title), !t.template && h('span', null, trCap(trDate(f.date, true))), trTime(f) && h('span', { className: 'obc-mono' }, trTime(f)), locName && h('span', null, locName)),
			h('span', { className: 'obc-small', style: { color: span && total > span ? 'var(--obc-warn)' : 'var(--obc-muted)' } }, span ? sprintf(__('%1$d van %2$d minuten ingedeeld', 'online-basketball-coach'), total, span) : sprintf(__('%d minuten ingedeeld', 'online-basketball-coach'), total)),
			t.updated_by && h('span', { className: 'obc-muted obc-small' }, sprintf(__('Laatst bewerkt door %s', 'online-basketball-coach'), t.updated_by)));
		const title = t.template ? t.title : trCap(trDate(t.date, true)) + (t.start_time ? ' · ' + t.start_time : '');
		const filled = (keys) => keys.some((k) => f.notes && f.notes[k] && f.notes[k].trim());
		const tabs = t.template ? [['program', __('Programma', 'online-basketball-coach')], ['facts', __('Gegevens', 'online-basketball-coach')]]
			: [['program', __('Programma', 'online-basketball-coach')], ['prep', __('Voor de training', 'online-basketball-coach') + (filled(['announcements', 'absent', 'focus']) ? ' •' : '')], ['reflect', __('Reflectie', 'online-basketball-coach') + (filled(['learned', 'good', 'better']) ? ' •' : '')], ['facts', __('Gegevens', 'online-basketball-coach')]];
		const cur = tabs.some((x) => x[0] === tab) ? tab : 'program';
		const meta = [!t.template && trTime(f), !t.template && locName, span ? sprintf(__('%1$d van %2$d min ingedeeld', 'online-basketball-coach'), total, span) : sprintf(__('%d min ingedeeld', 'online-basketball-coach'), total)].filter(Boolean).join(' · ');
		const program = h('div', { className: 'obc-trlayout' },
			h('div', { className: 'obc-trlayout__main' },
				mismatch && h('div', { className: 'obc-trfit', role: 'status' },
					h('span', null, sprintf(__('De training duurt %1$d minuten, de blokken samen %2$d.', 'online-basketball-coach'), span, f.blocks.reduce((n, b) => n + trLen(b), 0))),
					h(Btn, { size: 'sm', onClick: fitNow }, sprintf(__('Tijden verdelen over %d minuten', 'online-basketball-coach'), span))),
				f.blocks.map(blockCard),
				edit && f.blocks.length < 10 && h('div', null, h(Btn, { kind: 'ghost', onClick: () => blocks((bs) => bs.concat([{ _k: trK(), name: '', minutes: '', items: [] }])) }, __('+ Blok', 'online-basketball-coach')))),
			weekCard && h('div', { className: 'obc-trlayout__side' }, weekCard));
		const small = window.matchMedia && window.matchMedia('(max-width: 1020px)').matches;
		const court = !t.template && (sub === 'zaal' || (sub !== 'bewerken' && small));
		const toEdit = (k) => { setTab(k || 'program'); go('trainingen/' + t.id + '/bewerken'); };
		const dialogs = h(Fragment, null,
			dlg === 'given' && week !== undefined && h(TrainingGiven, { ctx, t, week, covered, onClose: () => setDlg(null), onDone: (r) => { setDlg(null); set(r); } }));
		if (court) {
			return h(Fragment, null,
				h(TrainingCourt, { ctx, t, f, week, exd, locName, prev, dirty, busy, onSave: save, onEdit: toEdit, onGiven: () => setDlg('given') }),
				dialogs);
		}
		return h(Page, {
			back, title,
			eyebrow: t.template ? __('Sjabloon', 'online-basketball-coach') : [t.team && t.team.name, t.team && t.team.category].filter(Boolean).join(' · '),
			actions: h(Fragment, null,
				trStatus(t),
				edit && h(Btn, { kind: dirty ? 'primary' : undefined, disabled: busy || !dirty, title: dirty ? undefined : __('Er zijn geen wijzigingen om op te slaan.', 'online-basketball-coach'), onClick: save }, busy ? __('Bezig…', 'online-basketball-coach') : dirty ? __('Opslaan', 'online-basketball-coach') : __('Opgeslagen', 'online-basketball-coach')),
				!t.template && h(Btn, { onClick: () => go('trainingen/' + t.id + '/zaal') }, __('Zaalversie', 'online-basketball-coach')),
				CFG.demo ? demoPdf(__('Afdrukken', 'online-basketball-coach')) : h(Btn, { onClick: () => setDlg('print') }, __('Afdrukken', 'online-basketball-coach')),
				edit && !t.template && (t.status === 'given' ? h(Btn, { onClick: notGiven }, __('Toch niet gegeven', 'online-basketball-coach')) : h(Btn, { kind: 'primary', disabled: dirty, title: dirty ? __('Sla eerst je wijzigingen op.', 'online-basketball-coach') : undefined, onClick: () => setDlg('given') }, __('Training gegeven', 'online-basketball-coach')))),
		},
			h(ErrorNote, { error: err, onClose: () => setErr(null) }),
			!edit && h(Alert, { tone: 'info' }, __('Je bekijkt deze training.', 'online-basketball-coach')),
			h('p', { className: 'obc-muted obc-small', style: { margin: '-6px 0 0' } }, meta),
			h(Tabs, { tabs, value: cur, onChange: setTab }),
			cur === 'program' && program,
			cur === 'prep' && h('div', { className: 'obc-trnarrow' }, prepCard),
			cur === 'reflect' && h('div', { className: 'obc-trnarrow' }, reflectCard),
			cur === 'facts' && h('div', { className: 'obc-trnarrow obc-stack' }, facts,
				h('div', { className: 'obc-inline', style: { flexWrap: 'wrap' } },
					(edit || !t.template) && s.data.teams.length > 0 && h(Btn, { onClick: () => setDlg('copy') }, t.template ? __('Training maken met dit sjabloon', 'online-basketball-coach') : __('Kopiëren', 'online-basketball-coach')),
					edit && h(Btn, { kind: 'danger', onClick: del }, t.template ? __('Sjabloon verwijderen', 'online-basketball-coach') : __('Training verwijderen', 'online-basketball-coach')))),
			dirty && h('div', { role: 'region', className: 'obc-trsave', 'aria-label': __('Wijzigingen', 'online-basketball-coach'), style: { position: 'sticky', bottom: '12px', zIndex: 5, display: 'flex', gap: '8px', alignItems: 'center', justifyContent: 'flex-end', flexWrap: 'wrap', background: 'var(--obc-ink)', color: '#fff', borderRadius: 'var(--obc-radius)', padding: '10px 14px', marginTop: '16px', boxShadow: '0 8px 24px rgba(0,0,0,.18)' } },
				h('span', { style: { flex: 1, fontSize: '14px' } }, __('Niet opgeslagen wijzigingen', 'online-basketball-coach')),
				h(Btn, { kind: 'ghost', onClick: undo, style: { color: '#fff' } }, __('Ongedaan maken', 'online-basketball-coach')),
				h(Btn, { kind: 'primary', disabled: busy, onClick: save }, busy ? __('Bezig…', 'online-basketball-coach') : __('Opslaan', 'online-basketball-coach'))),
			pick != null && exd && h(TrainingPicker, { ctx, d: exd, week, block: f.blocks[pick] ? f.blocks[pick].name : '', onClose: () => setPick(null), onAdd: (eid) => setBlock(pick, { items: f.blocks[pick].items.concat([{ _k: trK(), exercise_id: eid, note: '', minutes: '' }]) }) }),
			view && exd && exd.items.find((x) => x.id === view && !x.light) && h(ExerciseView, { ctx, d: exd, item: exd.items.find((x) => x.id === view), onClose: () => setView(null) }),
			dlg === 'print' && h(TrainingPrint, { ctx, t, f, week, exd, locName, onClose: () => setDlg(null) }),
			dlg === 'copy' && h(TrainingCopy, { ctx, t, teams: s.data.teams, onClose: () => setDlg(null) }),
			dlg === 'given' && h(TrainingGiven, { ctx, t, week, covered, onClose: () => setDlg(null), onDone: (r) => { setDlg(null); set(r); } }));
	}

	/* ================= Leerlijn (v3): age → theme → learning goal → exercise ================= */

	const LRN_PH = { A: __('Aanleren', 'online-basketball-coach'), T: __('Toepassen', 'online-basketball-coach'), V: __('Verbeteren', 'online-basketball-coach') };
	const LRN_PHO = { A: 1, T: 2, V: 3 };
	const LRN_PHD = { A: __('Nieuwe techniek oefenen in eenvoudige situaties.', 'online-basketball-coach'), T: __('Gebruik de vaardigheid in spelvormen.', 'online-basketball-coach'), V: __('Sneller en effectiever uitvoeren onder druk.', 'online-basketball-coach') };
	const LRN_AGES = ['U10', 'U12', 'U14', 'U16', 'U18', 'U20'];
	const lrnDot = (p, size) => h('span', { className: 'obc-lrn-dot obc-lrn-dot--' + p, style: size ? { width: size + 'px', height: size + 'px', fontSize: Math.round(size * 0.52) + 'px' } : undefined, 'aria-hidden': true }, p);
	const lrnChip = (p) => (p ? h('span', { className: 'obc-lrn-chip obc-lrn-chip--' + p, title: LRN_PHD[p] }, lrnDot(p), LRN_PH[p]) : null);
	/** Index of the leerlijn: skill code → skill, goal code → goal. */
	const lrnIndex = (L) => ({ skill: Object.fromEntries(L.skills.map((s) => [s.code, s])), goal: Object.fromEntries(L.goals.map((g) => [g.code, g])), pr: Object.fromEntries(L.principles.map((p) => [p.id, p])) });
	/** Does an exercise suit this goal at this age? → {phase, primary} or null. */
	const lrnMatch = (ix, x, age, goal) => {
		const lr = x.lrn || {}; const ph = lr.ages && lr.ages[age];
		if (!ph) return null;
		const act = (lr.skills || []).map((c) => ix.skill[c]).filter((s) => s && s.goal === goal && s.ages[age]);
		if (!act.length) return null;
		return { phase: ph, primary: act.some((s) => s.ages[age] === ph) };
	};
	/** Coach language of the principles most linked to a goal's active skills. */
	const lrnCoach = (ix, L, g, age) => lrnPrinciples(ix, L, g, age).map((p) => p.coach);
	/** How many skills are in each phase: skills with .phase, or (with age) with .ages[age]. */
	const lrnMixOf = (skills, age) => { const c = { A: 0, T: 0, V: 0 }; (skills || []).forEach((k) => { const p = age ? (k.ages || {})[age] : k.phase; if (c[p] != null) c[p]++; }); return c; };
	const LRN_BAR = { A: '#a8d2ec', T: '#4f9fd0', V: '#00658b' };
	/** The phases of a goal's skills at an age, in order: ['A'], or ['A', 'V'] when the goal mixes phases. */
	const lrnPhases = (L, code, age) => ['A', 'T', 'V'].filter((p) => L.skills.some((k) => k.goal === code && (k.ages || {})[age] === p));
	/** Is a skill new at this age: trained now, but not at the age before (not at the first age). */
	const lrnIsNew = (k, age) => { const i = LRN_AGES.indexOf(age); return i > 0 && !!(k.ages || {})[age] && !(k.ages || {})[LRN_AGES[i - 1]]; };
	const lrnPhSay = (ps) => ps.map((p) => LRN_PH[p].toLowerCase()).join(' en ');
	/** Phase pill: one phase, or the phases side by side ("A/V") for a goal whose skills are in more phases. */
	const lrnPhPill = (ps, extra) => ps.length === 1
		? h('span', Object.assign({ className: 'obc-op__ph obc-op__ph--' + ps[0] }, extra || {}), ps[0])
		: h('span', Object.assign({ className: 'obc-op__ph obc-op__ph--mix obc-op__ph--n' + ps.length }, extra || {}), ps.map((p) => h('i', { key: p, className: 'obc-op__ph--' + p }, p)));
	/** A skill name inside a sentence: small first letter, except names that start with a fixed term. */
	const lrnInLine = (n) => (/^(Dish|Help|NBA|[A-Z]{2})/.test(n) || /^\S[A-Z]/.test(n) ? n : n.charAt(0).toLowerCase() + n.slice(1));
	const lrnList = (xs) => (xs.length > 4 ? xs.slice(0, 3).concat([sprintf(__('nog %d vaardigheden', 'online-basketball-coach'), xs.length - 3)]) : xs).reduce((t, x, i, all) => t + (i === 0 ? '' : i === all.length - 1 ? ' ' + __('en', 'online-basketball-coach') + ' ' : ', ') + x, '');
	/**
	 * Leeraccent of a goal at an age: what the platform admin wrote for that age, or a sentence from the skills
	 * ("Dish-pass aanleren, kick-out pass verbeteren.").
	 */
	const lrnAccent = (L, g, age) => {
		const own = ((g && g.accent) || {})[age];
		if (own) return own;
		const sk = L.skills.filter((k) => k.goal === g.code && (k.ages || {})[age]);
		const verb = { A: __('aanleren', 'online-basketball-coach'), T: __('toepassen', 'online-basketball-coach'), V: __('verbeteren', 'online-basketball-coach') };
		const parts = ['A', 'T', 'V'].map((p) => { const xs = sk.filter((k) => k.ages[age] === p).map((k) => lrnInLine(k.name)); return xs.length ? lrnList(xs) + ' ' + verb[p] : ''; }).filter(Boolean);
		if (!parts.length) return '';
		const t = parts.join(', ') + '.';
		return t.charAt(0).toUpperCase() + t.slice(1);
	};
	/**
	 * A goal's skills per phase: a small bar and the counts ("1 A · 3 V"). With onPick each count is a button that
	 * shows only the skills in that phase.
	 */
	function LrnMix({ c, onPick, on }) {
		const ps = ['A', 'T', 'V'].filter((p) => c[p] > 0);
		if (!ps.length) return null;
		const say = ps.map((p) => c[p] + ' ' + LRN_PH[p].toLowerCase()).join(', ');
		return h('span', { className: 'obc-lrn-mix', title: say },
			h('span', { className: 'obc-lrn-mix__bar', 'aria-hidden': true }, ps.map((p) => h('i', { key: p, style: { flex: c[p], background: LRN_BAR[p] } }))),
			h('span', { className: 'obc-lrn-mix__n', 'aria-label': onPick ? undefined : say }, ps.map((p, i) => h(Fragment, { key: p },
				i > 0 && h('span', { className: 'obc-lrn-mix__sep', 'aria-hidden': true }, '·'),
				onPick
					? h('button', { type: 'button', className: cx('obc-lrn-mix__c', on === p && 'is-on'), 'aria-pressed': on === p, title: sprintf(__('Alleen de %1$d vaardigheden in de fase %2$s', 'online-basketball-coach'), c[p], LRN_PH[p].toLowerCase()), onClick: (e) => { e.stopPropagation(); onPick(p); } }, h('b', null, c[p]), ' ' + p)
					: h('span', { 'aria-hidden': true }, h('b', null, c[p]), ' ' + p)))));
	}

	/** Address of a leerlijn step: overview of an age, a goal, or a skill within the goal. */
	const lrnHash = (age, goal, skill) => 'leerlijn/' + [age, goal, skill].filter(Boolean).map(encodeURIComponent).join('/');
	const lrnParseHash = () => {
		const p = (window.location.hash || '').replace(/^#\/?/, '').split('/').map((x) => { try { return decodeURIComponent(x); } catch (e) { return x; } });
		const isAge = LRN_AGES.indexOf(p[1]) >= 0;
		// Without an age (#/leerlijn/<goal>): the goal at the age you looked at last.
		const g = isAge ? 2 : p[1] && p[1] !== 'eigen' ? 1 : 0;
		// An opened exercise of the goal: …/<goal>[/<skill>]/oefening/<id>.
		const xi = g ? p.indexOf('oefening', g + 1) : -1;
		const ex = xi > 0 && /^\d+$/.test(p[xi + 1] || '') ? +p[xi + 1] : null;
		return { own: p[1] === 'eigen', age: isAge ? p[1] : null, goal: g && p[g] ? p[g] : null, skill: g && p[g] && p[g + 1] && p[g + 1] !== 'oefening' ? p[g + 1] : null, ex };
	};

	/** The phase (and U22) chosen in the overview of all ages, for the goal that is opened next. */
	const lrnTakePick = (at) => {
		let r = null;
		try { r = JSON.parse(window.sessionStorage.getItem('obc_lrn_pick') || 'null'); window.sessionStorage.removeItem('obc_lrn_pick'); } catch (e) { r = null; }
		return r && r.goal === at.goal && r.age === at.age ? r : null;
	};

	/** Is the screen phone-sized? Follows resizing. */
	function useNarrow(px) {
		const q = '(max-width: ' + (px || 767) + 'px)';
		const get = () => !!(window.matchMedia && window.matchMedia(q).matches);
		const [on, setOn] = useState(get);
		useEffect(() => {
			if (!window.matchMedia) return undefined;
			const m = window.matchMedia(q); const f = () => setOn(m.matches);
			if (m.addEventListener) m.addEventListener('change', f); else m.addListener(f);
			return () => { if (m.removeEventListener) m.removeEventListener('change', f); else m.removeListener(f); };
		}, [q]);
		return on;
	}

	/** The blocks of a rich text: each paragraph, and each list item, is one block (html). */
	const exBlocks = (t) => {
		if (!exPlain(t)) return [];
		const el = document.createElement('div'); el.innerHTML = exHtml(t);
		const out = [];
		Array.from(el.childNodes).forEach((n) => {
			if (n.nodeType === 1 && /^(UL|OL)$/.test(n.tagName)) Array.from(n.children).forEach((li) => { if ((li.textContent || '').trim()) out.push(li.innerHTML); });
			else if ((n.textContent || '').trim()) out.push(n.nodeType === 1 ? n.innerHTML : n.textContent.replace(/[&<>]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;' })[c]));
		});
		return out;
	};
	/** "Cutter: wacht tot het screen staat." → ['Cutter', 'wacht tot het screen staat.'] (a short label before a colon). */
	const exLabelSplit = (html) => {
		const el = document.createElement('div'); el.innerHTML = html;
		const txt = (el.textContent || '').trim();
		const m = txt.match(/^([^:.!?]{2,28}):\s+(\S[\s\S]*)$/);
		if (!m) return null;
		return [m[1].trim(), m[2].charAt(0).toUpperCase() + m[2].slice(1)];
	};

	/**
	 * Exercises from the leerlijn in one window: cards with search and one phase filter, and the exercise itself in the same
	 * window (back to the list keeps filters, scroll and the chosen card). rows: [{ x, ph }] (ph = phase at this age).
	 */
	function LrnExWindow({ ctx, d, age, subject, crumbs, where, rows, ph0, open0, onClose, extra, backLabel }) {
		const [q, setQ] = useState('');
		const [ph, setPh] = useState(ph0 || null);
		const [openId, setOpenId] = useState(open0 || null);
		const [sec, setSec] = useState({});
		const [act, setAct] = useState(null);
		const listY = useRef(0); const lastCard = useRef(null);
		const box = useRef(null); const headRef = useRef(null);
		const narrow = useNarrow();
		const full = useFullExercises(ctx, d, openId ? [openId] : []);
		const [lrnL, setLrnL] = useState(null);
		useEffect(() => { let on = true; if (CFG.leerlijn) lrnLoad(ctx).then((L) => on && setLrnL(L)); return () => { on = false; }; }, [ctx.clubId]);
		const closeRef = useRef(onClose); closeRef.current = onClose;
		useEffect(() => {
			// Escape closes the page; a zoomed drawing catches Escape first (ImageZoom listens in the capture phase).
			const key = (e) => { if (e.key === 'Escape' && !act && !document.querySelector('.obc-dialog')) closeRef.current(); };
			document.addEventListener('keydown', key);
			return () => document.removeEventListener('keydown', key);
		}, [act]);
		// It is a page in the app (no window on top): start at its top, and back on the screen where you were.
		const [y0] = useState(() => window.scrollY); // where the screen under it was scrolled to
		useEffect(() => {
			toTop();
			return () => setTimeout(() => window.scrollTo(0, y0), 0);
		}, []);
		const norm = (v) => String(v || '').toLowerCase();
		const qq = norm(q).trim();
		const found = rows.filter((r) => !qq || norm(r.x.title).indexOf(qq) >= 0 || norm(exPlain(r.x.goal)).indexOf(qq) >= 0);
		const count = { A: 0, T: 0, V: 0 }; found.forEach((r) => { if (count[r.ph] != null) count[r.ph]++; });
		const list = ph ? found.filter((r) => r.ph === ph) : found;
		// The opened exercise steps through the filtered list (or all, when it is not in there).
		const nav = list.some((r) => r.x.id === openId) ? list : rows;
		const pos = nav.findIndex((r) => r.x.id === openId);
		const row = pos >= 0 ? nav[pos] : null;
		const item = row && full ? full.items.find((x) => x.id === row.x.id) : null;
		const focusHead = () => setTimeout(() => { if (headRef.current) headRef.current.focus({ preventScroll: true }); }, 0);
		function toTop() {
			const el = box.current; if (!el) return;
			const top = el.getBoundingClientRect().top + window.scrollY - 70;
			window.scrollTo(0, Math.max(0, top));
		}
		const openEx = (id) => { if (!openId) listY.current = window.scrollY; lastCard.current = id; setOpenId(id); setSec({}); setTimeout(toTop, 0); focusHead(); };
		const backToList = () => {
			setOpenId(null);
			setTimeout(() => {
				window.scrollTo(0, listY.current);
				const b = box.current && box.current.querySelector('[data-ex="' + lastCard.current + '"]');
				if (b) b.focus({ preventScroll: true });
			}, 0);
		};
		const clear = () => { setQ(''); setPh(null); };
		if (act && item && act === 'print') return h(ExercisePrint, { ctx, d: full, item, onClose: () => setAct(null) });
		if (act && item && act === 'add') return h(ExerciseToTraining, { ctx, item, onClose: () => setAct(null) });
		const pill = (p) => p ? h('span', { className: 'obc-exw__pill obc-gc__ph obc-gc__ph--' + p, title: LRN_PHD[p] }, LRN_PH[p]) : null;
		const crumbLine = (parts) => h('p', { className: 'obc-exw__crumbs' }, parts.filter(Boolean).map((c, i) => h(Fragment, { key: i }, i > 0 && h('span', { 'aria-hidden': true, className: 'obc-exw__sep' }, ' / '), c)));
		// Title "3-tegen-3: speel de vrije man": on the phone the part after the colon goes on its own line.
		const splitTitle = (t) => { const m = String(t || '').match(/^([^:]{2,60}):\s+(.+)$/); return m ? [m[1], m[2].charAt(0).toUpperCase() + m[2].slice(1)] : [t, null]; };
		const head = (title, sub, parts) => h('header', { className: 'obc-exw__head' },
			h('div', { className: 'obc-exw__headmain' },
				h('div', { className: 'obc-exw__titlerow' },
					age && h('span', { className: 'obc-exw__age' }, age),
					h('h2', { className: 'obc-exw__title', tabIndex: -1, ref: headRef }, title)),
				sub && h('p', { className: 'obc-exw__sub' }, sub),
				parts && crumbLine(parts)),
			h('button', { type: 'button', className: 'obc-exw__close', onClick: onClose, 'aria-label': __('Sluiten', 'online-basketball-coach') }, h('span', { 'aria-hidden': true }, '×')));
		let body;
		if (!openId) {
			const tab = (p, label, n) => h('button', { key: p || 'all', type: 'button', className: cx('obc-exw__tab', (ph || null) === p && 'is-on'), 'aria-pressed': (ph || null) === p, onClick: () => setPh(p) }, label + ' (' + n + ')');
			body = h(Fragment, null,
				head(narrow ? subject : sprintf(__('Oefeningen bij %s', 'online-basketball-coach'), subject), narrow ? plural(rows.length, __('%d oefening', 'online-basketball-coach'), __('%d oefeningen', 'online-basketball-coach')) : null, narrow ? null : crumbs),
				h('div', { className: 'obc-exw__body' },
					h('div', { className: 'obc-exw__tools' },
						h('input', { type: 'search', className: 'obc-input obc-exw__q', value: q, placeholder: narrow ? __('Zoeken', 'online-basketball-coach') : __('Zoek op titel of trainingsdoel', 'online-basketball-coach'), 'aria-label': __('Zoek op titel of trainingsdoel', 'online-basketball-coach'), onChange: (e) => setQ(e.target.value) }),
						narrow
							? h('label', { className: 'obc-exw__phsel' }, h('span', { className: 'obc-vh' }, __('Fase', 'online-basketball-coach')),
								h('select', { value: ph || '', onChange: (e) => setPh(e.target.value || null) },
									h('option', { value: '' }, sprintf(__('Alle fasen (%d)', 'online-basketball-coach'), found.length)), ['A', 'T', 'V'].map((p) => h('option', { key: p, value: p }, LRN_PH[p] + ' (' + count[p] + ')'))))
							: h('div', { className: 'obc-exw__tabs', role: 'group', 'aria-label': __('Filter op fase', 'online-basketball-coach') }, tab(null, __('Alle', 'online-basketball-coach'), found.length), ['A', 'T', 'V'].map((p) => tab(p, LRN_PH[p], count[p])))),
					h('p', { className: 'obc-vh', 'aria-live': 'polite' }, plural(list.length, __('%d oefening', 'online-basketball-coach'), __('%d oefeningen', 'online-basketball-coach'))),
					list.length ? h('ul', { className: 'obc-exw__grid' }, list.map((r) => h('li', { key: r.x.id, className: 'obc-exw__card' },
						h('div', { className: 'obc-exw__cardtop' }, pill(r.ph),
							h('button', { type: 'button', className: 'obc-exw__open', 'data-ex': r.x.id, onClick: () => openEx(r.x.id), 'aria-label': sprintf(__('%s openen', 'online-basketball-coach'), r.x.title) }, __('Openen', 'online-basketball-coach'), h('span', { 'aria-hidden': true }, ' ›'))),
						h('h3', { className: 'obc-exw__ctitle' }, h('a', { href: '#', tabIndex: -1, onClick: (e) => { e.preventDefault(); openEx(r.x.id); } }, r.x.title)),
						exPlain(r.x.goal) && h('p', { className: 'obc-exw__cgoal' }, exPlain(r.x.goal)))))
						: h('div', { className: 'obc-exw__none' },
							h('p', null, rows.length ? __('Geen oefeningen met deze zoekterm of fase.', 'online-basketball-coach') : __('Nog geen oefeningen gekoppeld.', 'online-basketball-coach')),
							rows.length > 0 && h(Btn, { onClick: clear }, __('Filters wissen', 'online-basketball-coach')))));
		} else {
			const tt = splitTitle(row ? row.x.title : '');
			const it = item && !item.light ? item : null;
			const dgs = it && d.diagrams !== false ? it.diagrams || [] : [];
			const imgs = it ? it.images || [] : [];
			const vids = it ? (it.videos || []).map((v) => ({ kind: 'video', url: v.url, embed: v.embed, host: v.host })) : [];
			const field = dgs.length ? ((dgs[0].field || {}).size === 'full' ? __('Heel veld', 'online-basketball-coach') : __('Half veld', 'online-basketball-coach')) : null;
			const meta = it ? [field].filter(Boolean) : [];
			const prins = it ? exPrinciples(lrnL, it) : [];
			// "Zo gaat het:" before a step says the same as the heading.
			const steps = it ? exBlocks(exHow(it)).map((x) => x.replace(/^\s*<strong>\s*Zo gaat het:?\s*<\/strong>:?\s*/i, '').replace(/^./, (c) => c.toUpperCase())) : [];
			const tips = it ? exBlocks(it.coaching) : [];
			const tipRows = tips.map(exLabelSplit);
			// On the phone each part folds open (several at a time); on a wider screen everything is shown.
			const part = (k, title, content, extra) => {
				const on = !narrow || !!sec[k];
				return h('section', { key: k, className: cx('obc-exw__sec', 'obc-exw__sec--' + k, extra) },
					narrow ? h('h3', { className: 'obc-exw__h3' }, h('button', { type: 'button', className: 'obc-exw__fold', 'aria-expanded': on, 'aria-controls': 'obc-exw-' + k, onClick: () => setSec(Object.assign({}, sec, { [k]: !on })) }, h('span', null, title), gcChevron(on)))
						: h('h3', { className: 'obc-exw__h3' }, title),
					on && h('div', { id: 'obc-exw-' + k, className: 'obc-exw__secbody' }, content));
			};
			const media = dgs.length ? h(DiagramSlider, { list: dgs, zoomText: __('Vergroot tekening', 'online-basketball-coach') })
				: imgs.length ? h('div', { className: 'obc-eximgs' }, imgs.map((x, i) => h('figure', { key: x.n, className: 'obc-eximg' }, h('img', { src: x.url, alt: sprintf(__('Afbeelding %d', 'online-basketball-coach'), i + 1) })))) : null;
			const play = (steps.length || exPlain(it && it.question)) ? h(Fragment, null,
				steps.length > 0 && h('ol', { className: 'obc-exw__steps' }, steps.map((s, i) => h('li', { key: i }, h('span', { className: 'obc-exw__no', 'aria-hidden': true }, i + 1), h('div', { className: 'obc-wiki', dangerouslySetInnerHTML: { __html: s } })))),
				exPlain(it.question) && h('div', { className: 'obc-exw__ask' }, h('span', { className: 'obc-exw__asklabel' }, __('Decision-making accent', 'online-basketball-coach')), h('div', { className: 'obc-wiki', dangerouslySetInnerHTML: { __html: exHtml(it.question) } }))) : null;
			const care = tips.length ? (tipRows.every(Boolean)
				? h('dl', { className: 'obc-exw__tips' }, tipRows.map((r, i) => h(Fragment, { key: i }, h('dt', null, r[0]), h('dd', null, r[1]))))
				: h('ul', { className: 'obc-exw__tiplist' }, tips.map((s, i) => h('li', { key: i, className: 'obc-wiki', dangerouslySetInnerHTML: { __html: s } })))) : null;
			const prev = pos > 0 ? nav[pos - 1] : null; const next = pos >= 0 && pos < nav.length - 1 ? nav[pos + 1] : null;
			const go2 = (r) => { lastCard.current = r.x.id; setOpenId(r.x.id); setSec({}); setTimeout(toTop, 0); focusHead(); };
			body = h(Fragment, null,
				head(narrow ? tt[0] : (row ? row.x.title : ''), narrow ? tt[1] : null, narrow ? null : [].concat(where || [], pos >= 0 ? [sprintf(__('Oefening %1$d van %2$d', 'online-basketball-coach'), pos + 1, nav.length)] : [])),
				h('div', { className: 'obc-exw__body' },
					h('div', { className: 'obc-exw__backrow' },
						h('button', { type: 'button', className: 'obc-exw__back', onClick: backLabel ? onClose : backToList }, h('span', { 'aria-hidden': true }, '‹ '), backLabel || __('Terug naar oefeningen', 'online-basketball-coach')),
						row && pill(row.ph)),
					!it ? h(Loading) : h(Fragment, null,
						exPlain(it.situation) && h('section', { className: 'obc-exw__sit' },
							h('h3', { className: 'obc-exw__h3' }, __('Wedstrijdsituatie', 'online-basketball-coach')),
							h('div', { className: 'obc-wiki', dangerouslySetInnerHTML: { __html: exHtml(it.situation) } })),
						h('section', { className: 'obc-exw__goal' },
							h('h3', { className: 'obc-exw__h3' }, __('Trainingsdoel', 'online-basketball-coach')),
							exPlain(it.goal) ? h('div', { className: 'obc-wiki obc-exw__goaltext', dangerouslySetInnerHTML: { __html: exHtml(it.goal) } }) : h('p', { className: 'obc-muted' }, __('Nog niet ingevuld.', 'online-basketball-coach')),
							meta.length > 0 && h('p', { className: 'obc-exw__meta' }, meta.map((m, i) => h(Fragment, { key: i }, i > 0 && h('span', { 'aria-hidden': true }, ' • '), h('span', null, m)))),
							prins.length > 0 && h('p', { className: 'obc-exw__prins' }, h('span', { className: 'obc-exw__prlabel' }, prins.length === 1 ? __('Spelprincipe', 'online-basketball-coach') : __('Spelprincipes', 'online-basketball-coach')), prins.map((p) => h('span', { key: p.id, className: 'obc-exw__prin' }, p.name)))),
						(media || play) && h('div', { className: cx('obc-exw__two', !(media && play) && 'is-one') },
							media && part('field', dgs.length === 1 ? __('Beginopstelling', 'online-basketball-coach') : dgs.length ? __('Tekeningen', 'online-basketball-coach') : __('Afbeeldingen', 'online-basketball-coach'), media),
							play && part('play', __('Zo speel je', 'online-basketball-coach'), play)),
						care && part('care', __('Waar let je op?', 'online-basketball-coach'), care),
						exPlain(exVar(it)) && h('section', { className: 'obc-exw__sec obc-exw__sec--var' },
							h('h3', { className: 'obc-exw__h3' }, h('button', { type: 'button', className: 'obc-exw__fold', 'aria-expanded': !!sec.v, 'aria-controls': 'obc-exw-v', onClick: () => setSec(Object.assign({}, sec, { v: !sec.v })) }, h('span', null, narrow ? __('Variaties', 'online-basketball-coach') : __('Makkelijker of moeilijker maken', 'online-basketball-coach')), gcChevron(!!sec.v))),
							sec.v && h('div', { id: 'obc-exw-v', className: 'obc-exw__secbody obc-wiki', dangerouslySetInnerHTML: { __html: exVar(it) } })),
						vids.length > 0 && part('vid', __('Video’s', 'online-basketball-coach'), h(SkillMediaList, { media: vids })),
						h('div', { className: 'obc-exw__acts' },
							d.can_edit && h(Btn, { onClick: () => setAct('add') }, __('Aan training toevoegen', 'online-basketball-coach')),
							CFG.demo ? demoPdf(__('PDF / afdrukken', 'online-basketball-coach')) : h(Btn, { onClick: () => setAct('print') }, __('PDF / afdrukken', 'online-basketball-coach')),
							extra && extra(item).filter(Boolean).map(([l, fn, kind]) => h(Btn, { key: l, kind: kind || 'secondary', onClick: fn }, l)))),
					h('nav', { className: 'obc-exw__pager', 'aria-label': __('Andere oefening', 'online-basketball-coach') },
						prev ? h('button', { type: 'button', className: 'obc-exw__prev', onClick: () => go2(prev) }, h('span', { 'aria-hidden': true }, '‹ '), __('Vorige oefening', 'online-basketball-coach')) : h('span'),
						next && h('button', { type: 'button', className: 'obc-exw__next', onClick: () => go2(next) }, __('Volgende oefening', 'online-basketball-coach'), h('span', { 'aria-hidden': true }, ' ›')))));
		}
		return h('div', { className: 'obc-exw obc-exw--page', role: 'region', ref: box, 'aria-label': openId && row ? row.x.title : sprintf(__('Oefeningen bij %s', 'online-basketball-coach'), subject) }, body);
	}

	function Leerlijn({ ctx }) {
		const [s] = useLoad(() => api(ctx.base + '/leerlijn'), [ctx.clubId]);
		const [ex, , setEx] = useLoad(() => api(ctx.base + '/exercises'), [ctx.clubId]);
		const key = 'obc_lrn_age_' + ctx.clubId;
		// The address holds where you are: #/leerlijn/U14 (overview), #/leerlijn/U14/<goal>[/<skill>] or #/leerlijn/eigen,
		// so the back button and links from other screens (seizoensplanning, training) land on the right step.
		const at0 = lrnParseHash();
		const [age, setAgeS] = useState(() => { if (at0.age) return at0.age; try { return window.localStorage.getItem(key) || ''; } catch (e) { return ''; } });
		// An age from the address or chosen here; otherwise a coach starts at the age of his own team.
		const [ageSure, setAgeSure] = useState(!!at0.age);
		const [goal, setGoal] = useState(at0.goal);
		const [detail, setDetail] = useState(!!at0.goal);
		const [exWin, setExWin] = useState(null);
		const [exId, setExId] = useState(at0.ex);
		const [more, setMore] = useState(false);
		const [cOpen, setCOpen] = useState(null);
		const [cPick, setCPick] = useState(null);
		// The week a coach came from (weekplanning): its trainings on this goal are made here, after reading.
		const wkc = isCoachSimple(ctx.club, ctx.me) ? wkCtxGet(ctx.clubId) : null;
		const [wkS] = useLoad(() => (wkc && wkc.team ? api(ctx.base + '/season-plan/weken/trainingen' + qs({ team_id: wkc.team, week: wkc.week })) : Promise.resolve(null)), [wkc ? wkc.team + '-' + wkc.week : '']);
		const [cDay, setCDay] = useState(0);
		const [only, setOnly] = useState(at0.skill);
		const pick0 = useState(() => lrnTakePick(at0))[0];
		const [onlyPh, setOnlyPh] = useState(pick0 ? pick0.ph : null);
		const [u22, setU22] = useState(!!(pick0 && pick0.u22));
		// Overview: 'goals' (goals only), 'skills' (goals with their skills) or 'phase' (three columns A / T / V).
		const viewKey = 'obc_lrn_view';
		const [view, setViewS] = useState(() => { try { const v = window.localStorage.getItem(viewKey); return ['goals', 'skills', 'phase', 'pr', 'ages'].indexOf(v) >= 0 ? v : window.localStorage.getItem('obc_lrn_skills') === '0' ? 'goals' : 'skills'; } catch (e) { return 'skills'; } });
		const setView = (v) => { setViewS(v); try { window.localStorage.setItem(viewKey, v); } catch (e) { /* private mode */ } };
		const [phf, setPhf] = useBackState('lrn_phf', null);
		const [phOpen, setPhOpen] = useBackState('lrn_phopen', null);
		// Per spelprincipe: search, hide later principles, tab per game moment (phone), opened cards.
		const [prQ, setPrQ] = useBackState('lrn_prq', '');
		const [prHide, setPrHideS] = useState(() => { try { return window.localStorage.getItem('obc_lrn_prhide') === '1'; } catch (e) { return false; } });
		const setPrHide = (v) => { setPrHideS(v); try { window.localStorage.setItem('obc_lrn_prhide', v ? '1' : '0'); } catch (e) { /* private mode */ } };
		const [prDet, setPrDet] = useBackState('lrn_prdet', null);
		const [prOpen, setPrOpen] = useState({});
		// Eigen vaardigheden: its own page within Leerlijnen (#/leerlijn/eigen).
		const [ownOn, setOwnS] = useState(at0.own);
		const lrnOverview = (hh) => navScreen(hh) === 'leerlijn' && !/^#\/leerlijn\/(eigen|U\d+\/.)/.test(hh);
		const setOwn = (v) => { if (v) go('leerlijn/eigen'); else navUp('leerlijn', lrnOverview); };
		useEffect(() => {
			// Back, forward or a link: follow the address.
			const f = () => {
				if (navScreen(window.location.hash) !== 'leerlijn') return;
				const r = lrnParseHash();
				setOwnS(r.own);
				if (r.age) { setAgeS(r.age); setAgeSure(true); } else if (!r.goal && !r.own) setAgeSure(false);
				if (r.goal) { const pk = lrnTakePick(r); setGoal(r.goal); setDetail(true); setOnly(r.skill); setExWin(null); setExId(r.ex); if (pk) { setOnlyPh(pk.ph); setU22(!!pk.u22); } } else setDetail(false);
				try { window.scrollTo(0, 0); } catch (e) { /* no window */ }
			};
			window.addEventListener('hashchange', f);
			return () => window.removeEventListener('hashchange', f);
		}, []);
		useEffect(() => { if (detail && goal && s.data) { const g = (s.data.goals || []).find((x) => x.code === goal); if (g) navTitle(g.name); } });
		const page = (body) => h(Page, { title: __('Leerlijn', 'online-basketball-coach') }, body);
		if (s.error) return page(h(ErrorNote, { error: s.error }));
		if (!s.data) return page(h(Loading));
		// Archived own skills only keep a name for old links: not in the overviews.
		const L = Object.assign({}, s.data, { skills: s.data.skills.filter((x) => !x.archived) }); const ix = lrnIndex(s.data);
		const teamAges = L.teams.map((t) => t.age).filter((x) => LRN_AGES.indexOf(x) >= 0);
		const a = LRN_AGES.indexOf(age) >= 0 && (ageSure || !teamAges.length || teamAges.indexOf(age) >= 0) ? age : teamAges[0] || (LRN_AGES.indexOf(age) >= 0 ? age : 'U10');
		const setAge = (v) => {
			const wasDetail = detail;
			setAgeS(v); setAgeSure(true); setGoal(null); setDetail(false); setMore(false); setOnly(null); setOnlyPh(null); try { window.localStorage.setItem(key, v); } catch (e) { /* private mode */ }
			if (wasDetail) go(lrnHash(v)); else navReplace('#/' + lrnHash(v));
		};
		const items = ex.data ? ex.data.items : [];
		// A goal is on at this age by the leerlijn, or because an own skill of the club is trained there.
		const goalOn = (g) => !!(g && (g.ages[a] || L.skills.some((x) => x.own && x.goal === g.code && x.ages[a])));
		const themes = L.themes.map((t) => Object.assign({}, t, { goals: L.goals.filter((g) => g.theme === t.code && goalOn(g)) })).filter((t) => t.goals.length);
		const goalObj = goal && goalOn(ix.goal[goal]) ? ix.goal[goal] : null;
		const th = goalObj ? themes.find((t) => t.code === goalObj.theme) || null : null;
		const showDetail = !!(goalObj && detail);
		// The skills behind the goal that are trained at this age (with their phase).
		const goalSkills = goalObj ? L.skills.filter((x) => x.goal === goalObj.code && x.ages[a]) : [];
		// Opened from a count ("4 A"): only the skills in that phase.
		const phOn = onlyPh && goalSkills.some((x) => x.ages[a] === onlyPh) ? onlyPh : null;
		const nowSkills = phOn ? goalSkills.filter((x) => x.ages[a] === phOn) : goalSkills;
		const skillOn = only && nowSkills.some((x) => x.code === only) ? only : null;
		const allMatches0 = goalObj ? items.map((x) => ({ x, m: lrnMatch(ix, x, a, goalObj.code) })).filter((r) => r.m) : [];
		const hasSkill = (r, code) => ((r.x.lrn || {}).skills || []).indexOf(code) >= 0;
		const allMatches = phOn ? allMatches0.filter((r) => nowSkills.some((k) => hasSkill(r, k.code))) : allMatches0;
		const matches = skillOn ? allMatches.filter((r) => hasSkill(r, skillOn)) : allMatches;
		// Aanleren first, then toepassen, then verfijnen.
		const byPh = (x, y) => (LRN_PHO[x.m.phase] || 9) - (LRN_PHO[y.m.phase] || 9);
		const first = matches.filter((r) => r.m.primary).sort(byPh); const rest = matches.filter((r) => !r.m.primary).sort(byPh);
		const accent = (L.ages.find((x) => x.code === a) || {}).accent;
		const hidden = L.themes.length - themes.length;
		const allAges = view === 'ages';
		const vNum = (((L.version || {}).label || '').match(/\d+(\.\d+)+/) || [])[0];
		const vWhen = (L.version || {}).published_at ? new Date(L.version.published_at.replace(' ', 'T')) : null;
		const vMonth = vWhen && !isNaN(vWhen) ? vWhen.toLocaleDateString('nl-NL', { month: 'long', year: 'numeric' }) : '';
		const pick = (c, p, sk) => { NAV.keepY = window.scrollY; setU22(false); setGoal(c); setDetail(true); setOnly(sk || null); setOnlyPh(p || null); setMore(false); go(lrnHash(a, c, sk)); /* the hashchange handler scrolls up, after the list position is saved */ };
		// An exercise opens in the exercises window, with all exercises of this goal around it (previous / next).
		// It is a step in the address, so the browser's back button returns to the goal.
		const goalWin = (id) => { NAV.keepY = window.scrollY; go(lrnHash(a, goalObj.code, skillOn) + '/oefening/' + id); };
		const goalWinProps = () => ({ subject: goalObj.name, crumbs: [__('Leerlijn', 'online-basketball-coach'), th && th.name, goalObj.name], where: [goalObj.name, th && th.name], rows: first.concat(rest).map((r) => ({ x: r.x, ph: r.m.phase })), open0: exId, backLabel: sprintf(__('Terug naar %s', 'online-basketball-coach'), goalObj.name), onClose: () => navUp(lrnHash(a, goalObj.code, skillOn)) });
		const card = ({ x, m }) => h('li', { key: x.id, className: 'obc-exw__card' },
			h('div', { className: 'obc-exw__cardtop' },
				m.phase ? h('span', { className: 'obc-exw__pill obc-gc__ph obc-gc__ph--' + m.phase, title: LRN_PHD[m.phase] }, LRN_PH[m.phase]) : h('span'),
				h('button', { type: 'button', className: 'obc-exw__open', onClick: () => goalWin(x.id), 'aria-label': sprintf(__('%s openen', 'online-basketball-coach'), x.title) }, __('Openen', 'online-basketball-coach'), h('span', { 'aria-hidden': true }, ' ›'))),
			h('h3', { className: 'obc-exw__ctitle' }, h('a', { href: '#', tabIndex: -1, onClick: (e) => { e.preventDefault(); goalWin(x.id); } }, x.title)),
			exPlain(x.goal) && h('p', { className: 'obc-exw__cgoal' }, exPlain(x.goal)),
			x.n_diagrams > 0 && h('p', { className: 'obc-lrv-ex__meta' }, [x.n_diagrams > 0 && plural(x.n_diagrams, __('%d diagram', 'online-basketball-coach'), __('%d diagrammen', 'online-basketball-coach'))].filter(Boolean).join(' · ')));
		const ages = h('div', { role: 'group', 'aria-label': __('Leeftijd', 'online-basketball-coach'), className: 'obc-lrn__ages' }, LRN_AGES.map((x) => h('button', { key: x, type: 'button', 'aria-pressed': x === a, className: cx('obc-lrn__age', x === a && 'is-on'), onClick: () => setAge(x) }, x)));

		/* ----- overview: all goals of this age, per theme; a click opens the goal ----- */
		const openSkill = (g, x) => { pick(g, null, x); setTimeout(() => { const el = document.getElementById('obc-lrv-sk-' + x); if (el) el.scrollIntoView({ block: 'start' }); }, 60); };
		const skillsOf = (g) => L.skills.filter((x) => x.goal === g && x.ages[a]);
		const skillBtn = (g, x, dot) => h('button', { type: 'button', className: 'obc-lrv-gs__skill', title: LRN_PH[x.ages[a]], onClick: () => openSkill(g, x.code) }, dot && lrnDot(x.ages[a], 12), h('span', null, x.name), x.own);
		const withSkills = view === 'skills';
		const f = view === 'phase' || view === 'pr' || view === 'ages' ? null : phf;
		// With a phase filter: only goals with a skill in that phase, and only those skills.
		const shown = themes.map((t) => Object.assign({}, t, { goals: f ? t.goals.filter((g) => skillsOf(g.code).some((x) => x.ages[a] === f)) : t.goals })).filter((t) => t.goals.length);
		// Phase filter: one phase at a time (check mark + dark ring); "Alles tonen" clears it. A select on the phone.
		const legend = view === 'phase' ? null : h(Fragment, null,
			h('div', { className: 'obc-lrv__legend obc-lrv__phf', role: 'group', 'aria-label': __('Filter op fase', 'online-basketball-coach') },
				h('span', { className: 'obc-lrv__phlabel' }, __('Fase', 'online-basketball-coach')),
				['A', 'T', 'V'].map((p) => h('button', { key: p, type: 'button', className: cx('obc-lrv__phbtn', 'obc-gc__ph--' + p, phf === p && 'is-on'), 'aria-pressed': phf === p, title: sprintf(__('Alleen %s tonen', 'online-basketball-coach'), LRN_PH[p].toLowerCase()) + ': ' + LRN_PHD[p], onClick: () => setPhf(phf === p ? null : p) }, phf === p && h('span', { 'aria-hidden': true }, '✓ '), LRN_PH[p])),
				h('button', { type: 'button', className: cx('obc-lrv__phall', !f && 'is-on'), 'aria-pressed': !f, onClick: () => setPhf(null) }, __('Alles tonen', 'online-basketball-coach'))),
			h('label', { className: 'obc-lrv__viewpick obc-lrv__phpick' }, h('span', null, __('Fase', 'online-basketball-coach')),
				h('select', { value: f || '', onChange: (e) => setPhf(e.target.value || null) },
					h('option', { value: '' }, __('Alles tonen', 'online-basketball-coach')), ['A', 'T', 'V'].map((p) => h('option', { key: p, value: p }, LRN_PH[p])))));
		// Leerdoelen: a table per theme; the whole row opens the goal, with the number of skills per phase.
		const goalTable = h('div', { className: 'obc-lrt', role: 'table', 'aria-label': sprintf(__('Leerdoelen bij %s', 'online-basketball-coach'), a) },
			h('div', { className: 'obc-lrt__head', role: 'row' }, h('span', { role: 'columnheader' }, __('Thema', 'online-basketball-coach')), h('span', { role: 'columnheader' }, __('Leerdoel', 'online-basketball-coach')), h('span', { role: 'columnheader' }, __('Vaardigheden', 'online-basketball-coach'))),
			shown.map((t) => h('div', { key: t.code, className: 'obc-lrt__theme', role: 'rowgroup' },
				h('div', { className: 'obc-lrt__tname', role: 'rowheader' }, t.name),
				h('div', { className: 'obc-lrt__goals' }, t.goals.map((g) => {
					const c = lrnMixOf(skillsOf(g.code).filter((x) => !f || x.ages[a] === f), a);
					return h('button', { key: g.code, type: 'button', role: 'row', className: cx('obc-lrt__row', goalObj && goalObj.code === g.code && 'is-last'), onClick: () => pick(g.code, f || null) },
						h('span', { className: 'obc-lrt__gname', role: 'cell' }, g.name),
						h('span', { className: 'obc-lrt__counts', role: 'cell' }, ['A', 'T', 'V'].filter((p) => c[p] > 0).map((p) => h('span', { key: p, className: 'obc-gc__ph obc-gc__ph--' + p }, c[p] + ' ' + LRN_PH_LOW[p]))),
						h('span', { className: 'obc-lrt__go', 'aria-hidden': true }, '›'));
				})))));
		// Met vaardigheden: per theme a card; left the goal with its counts (whole goal), right the skills in the chosen phase.
		const skillTable = h('div', { className: 'obc-lrs' },
			h('div', { className: 'obc-lrs__head', 'aria-hidden': true }, h('span', null, __('Leerdoel', 'online-basketball-coach'), h('span', { className: 'obc-lrs__sub' }, ' / ' + __('alle fasen', 'online-basketball-coach'))), h('span', null, __('Vaardigheden', 'online-basketball-coach'), h('span', { className: 'obc-lrs__sub' }, ' / ' + (f ? LRN_PH_LOW[f] : __('alle fasen', 'online-basketball-coach'))))),
			shown.map((t) => h('section', { key: t.code, className: 'obc-lrs__theme', 'aria-label': t.name },
				h('h3', { className: 'obc-lrs__tname' }, t.name),
				t.goals.map((g) => {
					const all = skillsOf(g.code); const c = lrnMixOf(all, a); const sk = all.filter((x) => !f || x.ages[a] === f);
					return h('div', { key: g.code, className: cx('obc-lrs__row', goalObj && goalObj.code === g.code && 'is-last') },
						h('div', { className: 'obc-lrs__goal' },
							h('button', { type: 'button', className: 'obc-lrs__gname', onClick: () => pick(g.code) }, g.name),
							h('span', { className: 'obc-lrs__counts' }, ['A', 'T', 'V'].filter((p) => c[p] > 0).map((p) => c[p] + ' ' + LRN_PH_LOW[p]).join(' · '))),
						h('ul', { className: 'obc-lrs__skills', 'aria-label': sprintf(__('Vaardigheden bij %s', 'online-basketball-coach'), g.name) }, sk.map((x) => h('li', { key: x.code },
							h('button', { type: 'button', className: 'obc-lrs__skill', onClick: () => openSkill(g.code, x.code) },
								h('span', { className: 'obc-lrs__sname' }, x.name, x.own),
								!f && h('span', { className: 'obc-lrs__ph obc-lrs__ph--' + x.ages[a] }, LRN_PH_LOW[x.ages[a]]),
								h('span', { className: 'obc-lrt__go', 'aria-hidden': true }, '›'))))));
				}))));
		const listView = view === 'goals' ? goalTable : view === 'skills' ? skillTable : h('div', { className: 'obc-lrv__grid' }, shown.map((t) => h('div', { key: t.code, className: cx('obc-lrv__row', withSkills && 'obc-lrv__row--sk') },
			h('div', { className: 'obc-lrv__theme' }, t.name),
			h('div', { className: withSkills ? 'obc-lrv__goals' : 'obc-lrv__chips' }, t.goals.map((g) => {
				const on = !!goalObj && goalObj.code === g.code;
				const chip = h('div', { key: g.code, className: cx('obc-lrv-chip', on && 'is-on') },
					h('button', { type: 'button', className: 'obc-lrv-chip__name', 'aria-pressed': on, onClick: () => pick(g.code) }, g.name),
					h(LrnMix, { c: lrnMixOf(skillsOf(g.code), a), onPick: (p) => pick(g.code, p) }));
				if (!withSkills) return chip;
				const sk = skillsOf(g.code).filter((x) => !f || x.ages[a] === f);
				return h('div', { key: g.code, className: 'obc-lrv-gs' }, chip,
					h('ul', { className: 'obc-lrv-gs__skills' }, sk.map((x) => h('li', { key: x.code }, skillBtn(g.code, x, true)))));
			})))));
		// Per fase: totals for the whole age, then per theme (collapsible) one row per goal on a shared A / T / V grid.
		const phTotal = { A: 0, T: 0, V: 0 };
		themes.forEach((t) => t.goals.forEach((g) => skillsOf(g.code).forEach((x) => { if (phTotal[x.ages[a]] != null) phTotal[x.ages[a]] += 1; })));
		const openList = phOpen || (themes[0] ? [themes[0].code] : []);
		const toggleTheme = (c) => setPhOpen(openList.indexOf(c) >= 0 ? openList.filter((x) => x !== c) : openList.concat([c]));
		const skLink = (g, x) => h('a', { href: lrnHash(a, g, x.code), className: 'obc-lrf__skill', onClick: (e) => { e.preventDefault(); openSkill(g, x.code); } }, h('span', null, x.name, x.own), h('span', { className: 'obc-lrt__go', 'aria-hidden': true }, '›'));
		const phaseView = h('div', { className: 'obc-lrf' },
			h('div', { className: 'obc-lrf__heads' }, ['A', 'T', 'V'].map((p) => h('div', { key: p, className: 'obc-lrf__head obc-lrf__head--' + p },
				h('div', { className: 'obc-lrf__headtop' }, h('h3', null, LRN_PH[p]), h('span', null, plural(phTotal[p], __('%d vaardigheid', 'online-basketball-coach'), __('%d vaardigheden', 'online-basketball-coach')))),
				h('p', null, LRN_PHD[p])))),
			themes.map((t) => {
				const on = openList.indexOf(t.code) >= 0; const id = 'obc-lrf-' + t.code;
				return h('section', { key: t.code, className: cx('obc-lrf__theme', on && 'is-open') },
					h('h3', { className: 'obc-lrf__tname' }, h('button', { type: 'button', 'aria-expanded': on, 'aria-controls': id, onClick: () => toggleTheme(t.code) }, h('span', null, t.name), h('span', { className: 'obc-lrf__chev', 'aria-hidden': true }, gcChevron(on)))),
					on && h('div', { id, className: 'obc-lrf__body' },
						t.goals.map((g) => {
							const sk = skillsOf(g.code);
							return h('div', { key: g.code, className: 'obc-lrf__goal' },
								h('a', { href: lrnHash(a, g.code), className: 'obc-lrf__gname', onClick: (e) => { e.preventDefault(); pick(g.code); } }, g.name, h('span', { 'aria-hidden': true }, '›')),
								h('div', { className: 'obc-lrf__grid' }, ['A', 'T', 'V'].map((p) => {
									const xs = sk.filter((x) => x.ages[a] === p);
									return h('div', { key: p, className: cx('obc-lrf__cell', !xs.length && 'is-empty') },
										h('span', { className: 'obc-lrf__cellph obc-gc__ph obc-gc__ph--' + p }, LRN_PH[p] + ' · ' + xs.length),
										xs.length ? h('ul', null, xs.map((x) => h('li', { key: x.code }, skLink(g.code, x))))
											: h('span', { className: 'obc-lrf__none' }, h('span', { 'aria-hidden': true }, '—'), h('span', { className: 'obc-vh' }, __('Geen vaardigheid in deze fase', 'online-basketball-coach'))));
								})));
						}),
						h('p', { className: 'obc-lrf__note' }, sprintf(__('Een streepje betekent dat dit leerdoel bij %s geen vaardigheid in die fase heeft.', 'online-basketball-coach'), a))));
			}));
		/* ----- per game principle: the skills linked to each principle ----- */
		const prIds = (x) => lrnIds(x.pr);
		const ageSkills = L.skills.filter((x) => x.ages[a]);
		// Without any roles in the leerlijn yet, every link counts as kern (the view as it was before roles).
		const hasRoles = L.skills.some((x) => x.kern || x.basis);
		const isKern = (x, id) => !hasRoles || lrnIds(x.kern).indexOf(id) >= 0;
		const ageIx = (v) => LRN_AGES.indexOf(v);
		const forAge = (list) => (list || []).filter((r) => (!r.van || ageIx(a) >= ageIx(r.van)) && (!r.tot || ageIx(a) <= ageIx(r.tot)));
		const norm = (v) => String(v || '').toLowerCase();
		const q = norm(prQ).trim();
		const hit = (v) => norm(v).indexOf(q) >= 0;
		const prList = (L.principles || []).map((p) => {
			const all = ageSkills.filter((x) => prIds(x).indexOf(p.id) >= 0);
			const pHit = !q || hit(p.name) || hit(p.en) || hit(p.coach) || hit(p.ex);
			const found = q ? all.filter((x) => hit(x.name) || hit((ix.goal[x.goal] || {}).name)) : [];
			const codes = all.map((x) => x.code);
			const exs = items.filter((x) => (x.lrn || {}).ages && x.lrn.ages[a] && ((x.lrn || {}).skills || []).some((c) => codes.indexOf(c) >= 0));
			const start = LRN_AGES.find((g) => p.ages && p.ages[g]);
			const texts = { alsdan: forAge(p.alsdan), vraag: forAge(p.vraag), situatie: forAge(p.situatie) };
			const tHit = !!q && ['alsdan', 'vraag', 'situatie'].some((k) => texts[k].some((r) => hit(r.als) || hit(r.dan) || hit(r.tekst)));
			// The skills counted on the card: with a search on a skill or goal only those, otherwise all (kern first, each once).
			const sk = q && !pHit && !tHit ? found : all;
			const kern = sk.filter((x) => isKern(x, p.id)); const help = sk.filter((x) => !isKern(x, p.id));
			return { p, all, sk, kern, help, found, exs, texts, nt: texts.alsdan.length + texts.vraag.length + texts.situatie.length, on: !!(p.ages && p.ages[a]), start, show: !q || pHit || tHit || found.length > 0 };
		});
		const prAct = prList.filter((r) => r.on);
		const prShown = prList.filter((r) => r.show && (r.on || !prHide));
		const moments = []; prList.forEach((r) => { if (moments.indexOf(r.p.moment) < 0) moments.push(r.p.moment); });
		const momName = (m) => m === 'Alle spelmomenten' ? __('Overkoepelende principes', 'online-basketball-coach') : m;
		const momOf = moments.map((m) => ({ m, rows: prShown.filter((r) => r.p.moment === m) })).filter((x) => x.rows.length);
		const linked = {}; prAct.forEach((r) => r.all.forEach((x) => { linked[x.code] = 1; }));
		const shownSk = {}; prShown.filter((r) => r.on).forEach((r) => r.sk.forEach((x) => { shownSk[x.code] = 1; }));
		const qf = (x) => !q || hit(x.name) || hit((ix.goal[x.goal] || {}).name);
		const unl = ageSkills.filter((x) => !linked[x.code] && !(x.basis && !prIds(x).length) && qf(x));
		const basis = ageSkills.filter((x) => x.basis && !prIds(x).length && qf(x));
		const seeUnl = L.can_edit;
		const isOver = (r) => r.p.moment === 'Alle spelmomenten';
		const nPr = prShown.filter((r) => r.on && !isOver(r)).length; const nOver = prShown.filter((r) => r.on && isOver(r)).length;
		const togglePr = (k) => setPrOpen(Object.assign({}, prOpen, { [k]: !prOpen[k] }));
		const two = (id) => String(id).padStart(2, '0');
		const phCounts = (list) => { const c = lrnMixOf(list, a); return ['A', 'T', 'V'].filter((x) => c[x] > 0).map((x) => c[x] + ' ' + LRN_PH_LOW[x]).join(' · '); };
		const phPill = (ph) => h('span', { className: 'obc-prc__pill obc-gc__ph obc-gc__ph--' + ph, title: LRN_PHD[ph] }, LRN_PH[ph]);
		const exBtn = (r) => h('button', { type: 'button', className: 'obc-prc__exbtn', disabled: !ex.data || !r.exs.length, onClick: () => prWin(r) }, ex.data ? sprintf(__('Oefeningen (%d)', 'online-basketball-coach'), r.exs.length) : __('Oefeningen', 'online-basketball-coach'), h('span', { 'aria-hidden': true }, ' ›'));
		const skTable = (list, label) => h('table', { className: 'obc-prc__tbl' },
			h('thead', null, h('tr', null, h('th', { scope: 'col' }, label), h('th', { scope: 'col' }, __('Leerdoel', 'online-basketball-coach')), h('th', { scope: 'col' }, __('Fase', 'online-basketball-coach')))),
			h('tbody', null, list.map((x) => h('tr', { key: x.code, className: q && hit(x.name) ? 'is-hit' : undefined },
				h('td', null, h('a', { href: lrnHash(a, x.goal, x.code), className: 'obc-prc__skill', onClick: (e) => { e.preventDefault(); openSkill(x.goal, x.code); } }, x.name, x.own, h('span', { 'aria-hidden': true }, ' ›'))),
				h('td', { 'data-label': __('Leerdoel', 'online-basketball-coach') }, (ix.goal[x.goal] || {}).name),
				h('td', null, phPill(x.ages[a]))))));
		const prDetail = (r) => {
			const p = r.p; const tOn = prOpen['t' + p.id]; const hOn = prOpen['h' + p.id] || (q && r.help.some((x) => hit(x.name)));
			return h('section', { key: 'd' + p.id, id: 'obc-prd-' + p.id, className: 'obc-prc__detail', 'aria-label': p.name },
				h('header', { className: 'obc-prc__dhead' },
					h('h4', null, h('span', { className: 'obc-prc__no' }, two(p.id)), ' ', p.name, p.en && p.en !== p.name && h('span', { className: 'obc-prc__en' }, p.en)),
					h('span', { className: 'obc-prc__dn' }, plural(r.sk.length, __('%d vaardigheid', 'online-basketball-coach'), __('%d vaardigheden', 'online-basketball-coach')))),
				r.kern.length > 0 && skTable(r.kern, sprintf(__('Kernvaardigheden (%d)', 'online-basketball-coach'), r.kern.length)),
				r.help.length > 0 && h('div', { className: 'obc-prc__fold' },
					h('button', { type: 'button', 'aria-expanded': !!hOn, 'aria-controls': 'obc-prh-' + p.id, onClick: () => togglePr('h' + p.id) }, h('span', null, sprintf(__('Ondersteunend (%d)', 'online-basketball-coach'), r.help.length)), gcChevron(!!hOn)),
					hOn && h('div', { id: 'obc-prh-' + p.id }, skTable(r.help, __('Vaardigheid', 'online-basketball-coach')))),
				r.nt > 0 && h('div', { className: 'obc-prc__fold' },
					h('button', { type: 'button', 'aria-expanded': !!tOn, 'aria-controls': 'obc-prt-' + p.id, onClick: () => togglePr('t' + p.id) }, h('span', null, sprintf(__('Als … dan, coachvragen en spelsituaties bij %s', 'online-basketball-coach'), a)), gcChevron(!!tOn)),
					tOn && h('div', { id: 'obc-prt-' + p.id, className: 'obc-lrv-pr__tbody' },
						r.texts.alsdan.length > 0 && h('div', { className: 'obc-lrv-pr__tgroup' }, h('h5', null, __('Als … dan …', 'online-basketball-coach')), h('ul', { className: 'obc-lrv-pr__alsdan' }, r.texts.alsdan.map((t, i) => h('li', { key: i }, adLine(t))))),
						r.texts.vraag.length > 0 && h('div', { className: 'obc-lrv-pr__tgroup' }, h('h5', null, __('Coachvragen', 'online-basketball-coach')), h('ul', null, r.texts.vraag.map((t, i) => h('li', { key: i }, t.tekst)))),
						r.texts.situatie.length > 0 && h('div', { className: 'obc-lrv-pr__tgroup' }, h('h5', null, __('Spelsituaties', 'online-basketball-coach')), h('ul', null, r.texts.situatie.map((t, i) => h('li', { key: i }, t.tekst)))))),
				h('footer', { className: 'obc-prc__dfoot' },
					h('span', { className: 'obc-muted' }, [r.kern.length && plural(r.kern.length, __('%d kernvaardigheid', 'online-basketball-coach'), __('%d kernvaardigheden', 'online-basketball-coach')), r.help.length && plural(r.help.length, __('%d ondersteunende vaardigheid', 'online-basketball-coach'), __('%d ondersteunende vaardigheden', 'online-basketball-coach'))].filter(Boolean).join(' + ')),
					exBtn(r)));
		};
		const prCard = (r) => {
			const p = r.p; const det = prDet === p.id;
			return h('article', { key: p.id, className: cx('obc-prc', !r.on && 'is-later', det && 'is-open') },
				h('div', { className: 'obc-prc__top' },
					h('span', { className: 'obc-prc__no' }, two(p.id)),
					r.on ? phPill(p.ages[a]) : h('span', { className: 'obc-prc__later' }, r.start ? sprintf(__('vanaf %s', 'online-basketball-coach'), r.start) : __('niet in de leerlijn', 'online-basketball-coach'))),
				h('h4', { className: 'obc-prc__name' }, p.name),
				p.coach && h('p', { className: 'obc-prc__coach' }, p.coach),
				r.found.length > 0 && h('p', { className: 'obc-prc__found' }, __('Gevonden:', 'online-basketball-coach'), ' ', r.found.map((x, i) => h(Fragment, { key: x.code }, i > 0 && ', ', h('a', { href: lrnHash(a, x.goal, x.code), onClick: (e) => { e.preventDefault(); openSkill(x.goal, x.code); } }, x.name)))),
				h('div', { className: 'obc-prc__bottom' },
					r.on ? h('span', { className: 'obc-prc__counts' }, r.sk.length ? phCounts(r.sk) : __('Nog geen vaardigheden gekoppeld.', 'online-basketball-coach'))
						: h('span', { className: 'obc-prc__counts' }, r.start ? sprintf(__('Begint bij %s.', 'online-basketball-coach'), r.start) : __('Nog bij geen leeftijd.', 'online-basketball-coach')),
					r.on && h('button', { type: 'button', className: 'obc-prc__det', 'aria-expanded': det, 'aria-controls': 'obc-prd-' + p.id, onClick: () => setPrDet(det ? null : p.id) }, det ? __('Details sluiten', 'online-basketball-coach') : __('Details bekijken', 'online-basketball-coach'), gcChevron(det)),
					r.on && exBtn(r)));
		};
		const prWin = (r) => setExWin({ subject: r.p.name, crumbs: [__('Leerlijn', 'online-basketball-coach'), __('Per spelprincipe', 'online-basketball-coach'), momName(r.p.moment)], where: [r.p.name, momName(r.p.moment)], rows: r.exs.slice().sort((x, y) => String(x.title).localeCompare(String(y.title), LOCALE)).map((x) => ({ x, ph: x.lrn.ages[a] })) });
		const prView = h('div', { className: 'obc-lrv-pr obc-prv' },
			h('div', { className: 'obc-prv__tools' },
				h('input', { type: 'search', className: 'obc-input obc-prv__q', value: prQ, placeholder: __('Zoek op spelprincipe, leerdoel of vaardigheid', 'online-basketball-coach'), 'aria-label': __('Zoek op spelprincipe, leerdoel of vaardigheid', 'online-basketball-coach'), onChange: (e) => setPrQ(e.target.value) }),
				h('label', { className: 'obc-prv__only' }, h('input', { type: 'checkbox', checked: prHide, onChange: (e) => setPrHide(e.target.checked) }), sprintf(__('Alleen wat bij %s speelt', 'online-basketball-coach'), a))),
			h('p', { className: 'obc-prv__sum' }, [plural(nPr, __('%d spelprincipe', 'online-basketball-coach'), __('%d spelprincipes', 'online-basketball-coach')), plural(nOver, __('%d overkoepelend principe', 'online-basketball-coach'), __('%d overkoepelende principes', 'online-basketball-coach')), plural(Object.keys(shownSk).length, __('%d gekoppelde vaardigheid', 'online-basketball-coach'), __('%d gekoppelde vaardigheden', 'online-basketball-coach'))].join(' • ')),
			momOf.length === 0 ? h('p', { className: 'obc-muted' }, __('Niets gevonden.', 'online-basketball-coach')) : momOf.map((x) => h('section', { key: x.m, className: 'obc-prv__mom' },
				h('h3', null, momName(x.m)),
				h('div', { className: 'obc-prv__grid' }, x.rows.map((r) => [prCard(r), prDet === r.p.id && r.on && prDetail(r)])))),
			basis.length > 0 && h('details', { className: 'obc-lrv-pr__none obc-lrv-pr__basis' },
				h('summary', null, sprintf(__('Basis bij %1$s: %2$s', 'online-basketball-coach'), a, plural(basis.length, __('%d vaardigheid', 'online-basketball-coach'), __('%d vaardigheden', 'online-basketball-coach'))), h('span', { className: 'obc-muted obc-small' }, ' · ' + __('bewegen, voetenwerk en balgevoel: nodig voor alles, niet voor één spelprincipe', 'online-basketball-coach'))),
				themes.map((t) => { const sk = basis.filter((x) => (ix.goal[x.goal] || {}).theme === t.code); return sk.length > 0 && h('div', { key: t.code, className: 'obc-lrv-pr__nonetheme' },
					h('h4', null, t.name), h('ul', null, sk.map((x) => h('li', { key: x.code }, skillBtn(x.goal, x, true))))); })),
			seeUnl && unl.length > 0 && h('details', { className: 'obc-lrv-pr__none' },
				h('summary', null, sprintf(hasRoles ? __('Nog niet ingedeeld bij %1$s: %2$s', 'online-basketball-coach') : __('Zonder spelprincipe bij %1$s: %2$s', 'online-basketball-coach'), a, plural(unl.length, __('%d vaardigheid', 'online-basketball-coach'), __('%d vaardigheden', 'online-basketball-coach'))), h('span', { className: 'obc-muted obc-small' }, ' · ' + __('alleen zichtbaar voor de redactie', 'online-basketball-coach'))),
				themes.map((t) => { const sk = unl.filter((x) => (ix.goal[x.goal] || {}).theme === t.code); return sk.length > 0 && h('div', { key: t.code, className: 'obc-lrv-pr__nonetheme' },
					h('h4', null, t.name), h('ul', null, sk.map((x) => h('li', { key: x.code }, skillBtn(x.goal, x, true))))); })),
			null);
		const overview = h('div', { className: 'obc-lrv' },
			h('div', { className: 'obc-lrv__main' },
				h('div', { className: 'obc-lrv__bar' },
					h('div', { className: 'obc-lrv__views', role: 'radiogroup', 'aria-label': __('Weergave', 'online-basketball-coach') },
						LRN_VIEWS.map(([v, l]) => h('button', { key: v, type: 'button', role: 'radio', 'aria-checked': view === v, className: cx('obc-lrv__view', view === v && 'is-on'), onClick: () => setView(v) }, l))),
					h('label', { className: 'obc-lrv__viewpick' }, h('span', null, __('Weergave', 'online-basketball-coach')),
						h('select', { value: view, onChange: (e) => setView(e.target.value) }, LRN_VIEWS.map(([v, l]) => h('option', { key: v, value: v }, l))))),
				view !== 'pr' && view !== 'phase' && view !== 'ages' && h('div', { className: 'obc-lrv__bar2' },
					view !== 'phase' ? h('span', { className: 'obc-lrv__count' }, plural(shown.length, __('%d thema', 'online-basketball-coach'), __('%d thema\'s', 'online-basketball-coach')), ' · ', plural(shown.reduce((n, t) => n + t.goals.length, 0), __('%d leerdoel', 'online-basketball-coach'), __('%d leerdoelen', 'online-basketball-coach'))) : h('span'),
					legend),
				view !== 'pr' && view !== 'ages' && h('p', { className: 'obc-lrv__hint' }, view === 'goals' ? __('Kies een leerdoel voor uitleg, tips en oefeningen.', 'online-basketball-coach') : __('Kies een leerdoel of vaardigheid voor uitleg, tips en oefeningen.', 'online-basketball-coach')),
				view === 'ages' ? h(LrnAges, { L }) : view === 'phase' ? phaseView : view === 'pr' ? prView : shown.length ? listView : h('p', { className: 'obc-muted' }, sprintf(__('Bij %1$s staat niets in de fase %2$s.', 'online-basketball-coach'), a, LRN_PH[f] ? LRN_PH[f].toLowerCase() : '')),
				hidden > 0 && view !== 'pr' && view !== 'ages' && h('p', { className: 'obc-muted obc-small', style: { margin: 0 } }, (hidden === 1 ? sprintf(__('1 thema heeft bij %s nog geen leerdoelen en staat daarom niet in de lijst.', 'online-basketball-coach'), a) : sprintf(__('%1$d thema\'s hebben bij %2$s nog geen leerdoelen en staan daarom niet in de lijst.', 'online-basketball-coach'), hidden, a)))));

		/* ----- detail of one goal: explanation per skill, and the exercises ----- */
		// Opened from another screen (seizoensplanning, a training): a link straight back there.
		const origin = navOrigin();
		// A coach in the simple view gets a calmer page: no way into the whole leerlijn, the game principle with its
		// als-dan rules and coaching question for this age, and short section titles.
		const coach = isCoachSimple(ctx.club, ctx.me);
		const prins = goalObj ? lrnPrinciples(ix, L, goalObj, a) : [];
		const detailView = goalObj && h('div', { className: cx('obc-lrv-detail', coach && 'obc-lrv-detail--coach') },
			h('nav', { className: 'obc-lrv-crumbs', 'aria-label': __('Waar je bent', 'online-basketball-coach') },
				origin ? h('a', { className: 'obc-linkbtn obc-lrv-crumbs__from', href: origin.h, onClick: (e) => { e.preventDefault(); navBack(origin); } }, '← ' + origin.label)
					: coach && h('a', { className: 'obc-linkbtn obc-lrv-crumbs__from', href: '#/dashboard', onClick: (e) => { e.preventDefault(); go('dashboard'); } }, '← ' + __('Weekplanning', 'online-basketball-coach')),
				coach ? h('strong', null, goalObj.name) : h(Fragment, null, h('button', { type: 'button', className: 'obc-linkbtn', onClick: () => navUp(lrnHash(a), (hh) => lrnOverview(hh) && (hh.indexOf('/U') < 0 || hh.indexOf('/' + a) > 0)) }, (origin ? '' : '← ') + sprintf(__('Leerlijn %s', 'online-basketball-coach'), a)),
				th && h(Fragment, null, h('span', { 'aria-hidden': true }, '›'), h('span', null, th.name)),
				h('span', { 'aria-hidden': true }, '›'), h('strong', null, goalObj.name))),
			u22 && a === 'U20' && h('p', { className: 'obc-hint', style: { margin: 0 } }, __('U22 volgt de leerlijn van U20: dit zijn de fasen en oefeningen van U20.', 'online-basketball-coach')),
			h('section', { className: 'obc-blockhead obc-lrv-goal' },
				h(BlockCourt),
				h('div', { className: 'obc-blockhead__top' },
					h('span', { className: 'obc-blockhead__no' }, a),
					(() => { const ps = lrnPhases(L, goalObj.code, a); return ps.length > 0 && lrnPhPill(ps, { title: ps.length > 1 ? sprintf(__('Bij %1$s zitten de vaardigheden van dit leerdoel in de fasen %2$s.', 'online-basketball-coach'), a, lrnPhSay(ps)) : LRN_PH[ps[0]] + ' · ' + LRN_PHD[ps[0]] }); })()),
				h('h2', { className: 'obc-blockhead__title' }, goalObj.name),
				goalObj.desc && h('p', { className: 'obc-blockhead__focus obc-lrv-goal__desc' }, goalObj.desc),
				goalObj.look && h('p', { className: 'obc-blockhead__focus obc-lrv-goal__desc' }, h('strong', null, __('Waar let de trainer op? ', 'online-basketball-coach')), goalObj.look),
				lrnAccent(L, goalObj, a) && h('p', { className: 'obc-lrv-goal__accent' }, h('strong', null, sprintf(__('Leeraccent %s:', 'online-basketball-coach'), a) + ' '), lrnAccent(L, goalObj, a)),
				!coach && h('div', { className: 'obc-lrv-goal__foot' },
					th && h('div', { className: 'obc-lrv-goal__pr' },
						h('span', { className: 'obc-lrv-goal__prlabel' }, __('Thema', 'online-basketball-coach')),
						h('span', { className: 'obc-lrn-coach' }, th.name)),
					(() => { const pr = lrnCoach(ix, L, goalObj, a); return pr.length > 0 && h('div', { className: 'obc-lrv-goal__pr' },
						h('span', { className: 'obc-lrv-goal__prlabel' }, pr.length === 1 ? __('Spelprincipe', 'online-basketball-coach') : __('Spelprincipes', 'online-basketball-coach')),
						pr.map((c) => h('span', { key: c, className: 'obc-lrn-coach' }, c))); })())),
			coach && prins.length > 0 && h('section', { className: 'obc-lrv-prin' },
				h('div', { className: 'obc-lrv-sechead' }, h('h3', null, prins.length === 1 ? __('Spelprincipe', 'online-basketball-coach') : __('Spelprincipes', 'online-basketball-coach'))),
				prins.map((p) => { const rules = forAge(p.alsdan), qs2 = forAge(p.vraag); return h('div', { key: p.id, className: 'obc-card obc-lrv-prin__card' },
					h('strong', { className: 'obc-lrv-prin__name' }, p.name),
					p.coach && h('p', { className: 'obc-lrv-prin__coach' }, p.coach),
					rules.length > 0 && h('ul', { className: 'obc-wp__rules' }, rules.map((r, i) => h('li', { key: i }, adLine(r)))),
					qs2.length > 0 && h('p', { className: 'obc-wp__q' }, h('strong', null, __('Coachvraag', 'online-basketball-coach') + ' '), qs2.map((x) => '“' + x.tekst + '”').join(' '))); })),
			h(LrnTeamProgress, { ctx, teams: L.teams.filter((t) => t.age === a), goal: goalObj.code, quiet: coach }),
			h('section', { className: 'obc-lrv-skills' },
				h('div', { className: 'obc-lrv-sechead' },
					h('h3', null, coach ? __('Vaardigheden', 'online-basketball-coach') : sprintf(__('Vaardigheden die je bij %1$s traint voor %2$s', 'online-basketball-coach'), a, goalObj.name)),
					h('span', { className: 'obc-lrv-sechead__n' }, plural(nowSkills.length, __('%d vaardigheid', 'online-basketball-coach'), __('%d vaardigheden', 'online-basketball-coach')) + (phOn ? ' · ' + sprintf(__('alleen %s', 'online-basketball-coach'), LRN_PH[phOn].toLowerCase()) : '')),
					phOn && h('button', { type: 'button', className: 'obc-more', onClick: () => { setOnlyPh(null); setOnly(null); } }, sprintf(__('Alle %d vaardigheden tonen', 'online-basketball-coach'), goalSkills.length) + ' ›')),
				// Grouped by phase (Aanleren, Toepassen, Verbeteren); a skill that starts at this age is marked new.
				['A', 'T', 'V'].filter((p) => nowSkills.some((k) => k.ages[a] === p)).map((p) => h('div', { key: p, className: 'obc-lrv-skills__grp' },
					h('h4', { className: 'obc-lrv-skills__ph' }, lrnPhPill([p], { 'aria-hidden': true }), h('span', null, LRN_PH[p]), !coach && h('span', { className: 'obc-muted obc-small' }, LRN_PHD[p])),
				h('div', { className: 'obc-lrv-skills__list' }, nowSkills.filter((k) => k.ages[a] === p).map((k) => {
					const on = skillOn === k.code; const n = ex.data ? allMatches.filter((r) => hasSkill(r, k.code)).length : null; const media = k.media || []; const has = !!(k.desc || k.teach || media.length || k.club_add);
					return h('div', { key: k.code, id: 'obc-lrv-sk-' + k.code, className: cx('obc-lrv-skill', on && 'is-on') },
						h('button', { type: 'button', className: 'obc-lrv-skill__head', 'aria-expanded': on, onClick: () => { setOnly(on ? null : k.code); setMore(false); } },
							lrnDot(k.ages[a], 24),
							h('span', { className: 'obc-lrv-skill__name' }, k.name, k.own, lrnIsNew(k, a) && h('em', { className: 'obc-lrv-skill__new', title: sprintf(__('Nieuw bij %1$s: bij %2$s kwam deze vaardigheid nog niet voor.', 'online-basketball-coach'), a, LRN_AGES[LRN_AGES.indexOf(a) - 1]) }, __('nieuw', 'online-basketball-coach'))),
							n != null && h('span', { className: 'obc-muted obc-small obc-lrv-skill__n' }, plural(n, __('%d oefening', 'online-basketball-coach'), __('%d oefeningen', 'online-basketball-coach'))),
							h('span', { className: 'obc-lrv-skill__more' }, (has ? __('Uitleg', 'online-basketball-coach') : __('Oefeningen', 'online-basketball-coach')) + (on ? ' ▴' : ' ▾'))),
						on && h('div', { className: 'obc-lrv-skill__body' },
							(k.desc || k.teach || k.club_add) ? h(LrnSkillText, { skill: k, cols: true }) : h('p', { className: 'obc-muted obc-small', style: { margin: 0 } }, __('Nog geen uitleg bij deze vaardigheid. Hieronder de oefeningen.', 'online-basketball-coach')),
							media.length > 0 && h('div', { className: 'obc-lrv-skill__media' }, h(SkillMediaList, { media })),
							L.can_edit && !k.own && h('div', null, h(Btn, { size: 'sm', kind: 'ghost', onClick: () => { try { window.sessionStorage.setItem('obc_lrsk_open', k.code); } catch (e) { /* storage off */ } go('leerlijnbeheer'); } }, '✎ ' + __('Bewerken in Leerlijn beheren', 'online-basketball-coach')))));
				}))))),
			h('section', { className: 'obc-lrv-ex' },
				h('div', { className: 'obc-lrv-sechead' },
					h('h3', null, skillOn ? sprintf(__('Oefeningen voor %s', 'online-basketball-coach'), (nowSkills.find((k) => k.code === skillOn) || {}).name) : coach ? __('Oefeningen', 'online-basketball-coach') : sprintf(__('Oefeningen voor %s', 'online-basketball-coach'), goalObj.name)),
					ex.data && h('span', { className: 'obc-lrv-sechead__n' }, plural(matches.length, __('%d oefening', 'online-basketball-coach'), __('%d oefeningen', 'online-basketball-coach'))),
					skillOn && allMatches.length > 0 && h('button', { type: 'button', className: 'obc-more', onClick: () => setOnly(null) }, sprintf(__('Alle %d oefeningen van dit leerdoel', 'online-basketball-coach'), allMatches.length) + ' ›')),
				ex.error ? h(ErrorNote, { error: ex.error }) : !ex.data ? h(Loading) : matches.length === 0
					? h(EmptyState, { title: skillOn ? __('Nog geen oefeningen voor deze vaardigheid', 'online-basketball-coach') : __('Nog geen oefeningen voor dit leerdoel', 'online-basketball-coach'), text: sprintf(__('Er is nog geen oefening ingedeeld die bij %s past.', 'online-basketball-coach'), a) })
					: h(Fragment, null,
						h('ul', { className: 'obc-exw__grid' }, (first.length ? first : rest).map(card)),
						first.length > 0 && rest.length > 0 && (more ? h(Fragment, null, h('h3', { className: 'obc-lrv-ex__more' }, __('Meer oefeningen, in een andere fase', 'online-basketball-coach')), h('ul', { className: 'obc-exw__grid' }, rest.map(card)))
							: h('button', { type: 'button', className: 'obc-more', style: { alignSelf: 'flex-start' }, onClick: () => setMore(true) }, sprintf(__('Meer oefeningen (%d, andere fase)', 'online-basketball-coach'), rest.length) + ' ›')))));

		/* ----- the goal for a coach (simple view): what to train per phase, what to coach on, how far the team is ----- */
		const cTog = (k) => setCOpen(cOpen === k ? null : k);
		const cChev = (on) => h('span', { className: cx('obc-cg__chev', on && 'is-on'), 'aria-hidden': true }, '⌄');
		const cPhases = goalObj ? ['A', 'T', 'V'].filter((p) => goalSkills.some((k) => k.ages[a] === p)) : [];
		const cMain = allMatches0.filter((r) => r.m.primary && cPhases.indexOf(r.m.phase) >= 0).sort(byPh);
		const cLook = goalObj ? String(goalObj.look || '').split(/;\s*|\.\s+/).map((t) => t.trim().replace(/\.$/, '')).filter(Boolean).map((t) => t.charAt(0).toUpperCase() + t.slice(1) + '.') : [];
		const cDesc = goalObj ? (String(goalObj.desc || '').match(/^[^.!?]*[.!?]/) || [goalObj.desc || ''])[0] : '';
		// The trainings of the week on this goal (from the weekplanning): the exercises they practise are the core ones.
		const cWk = goalObj && wkc && wkc.age === a && wkS.data ? (wkS.data.trainings || []).filter((t) => t.goal && t.goal.goal === goalObj.code) : [];
		// The practice block of a training of the week (block key 'practice'; older answers: the second block).
		const cPx = (t) => { const i = t.blocks.findIndex((b) => b.key === 'practice'); return i >= 0 ? i : 1; };
		const cWkIds = (t) => (t.kind && t.kind.type === 'learn' ? [t.blocks[cPx(t)]] : t.blocks).reduce((o, b) => o.concat(((b && b.items) || []).filter((it) => it.exercise_id).map((it) => it.exercise_id)), []);
		const cLearn = cWk.find((t) => t.kind && t.kind.type === 'learn');
		const cWkKern = cLearn ? cWkIds(cLearn) : [];
		const cIn = (id) => cWk.filter((t) => cWkIds(t).indexOf(id) >= 0).map((t) => (t.kind && t.kind.n) || 1);
		const cKern = cWkKern.length ? cWkKern.map((id) => allMatches0.find((r) => r.x.id === id)).filter(Boolean) : cMain.slice(0, 2);
		const cRest = allMatches0.filter((r) => cKern.indexOf(r) < 0).sort(byPh);
		const cTeams = L.teams.filter((t) => t.age === a);
		const cPicked = cPick && cPick.g === goalObj.code ? cPick.ids : cKern.map((r) => r.x.id);
		const cIs = (id) => cPicked.indexOf(id) >= 0;
		const cFlip = (id) => setCPick({ g: goalObj.code, ids: cIs(id) ? cPicked.filter((x) => x !== id) : cPicked.concat([id]) });
		const cAll = allMatches0.filter((r) => cIs(r.x.id));
		const cMake = () => { try { window.sessionStorage.setItem(TR_NEW, JSON.stringify({ team: cTeams[0].id, title: goalObj.name, label: sprintf(__('Uit de leerlijn: %s', 'online-basketball-coach'), goalObj.name),
			blocks: [{ name: __('Warming-up', 'online-basketball-coach'), minutes: 15, items: [] }, { name: __('Kern', 'online-basketball-coach'), minutes: 40, items: cAll.map((r) => ({ exercise_id: r.x.id, note: '', minutes: 0 })) }, { name: __('Partijvorm', 'online-basketball-coach'), minutes: 25, items: [] }, { name: __('Afsluiting', 'online-basketball-coach'), minutes: 10, items: [] }] })); } catch (e) { /* private mode */ } go('trainingen'); };
		const cExPick = ({ x, m }, kern) => { const k = 'ex' + x.id, on = cOpen === k, sel = cIs(x.id);
			return h('div', { key: k, className: cx('obc-cg__ex', kern && 'obc-cg__ex--kern', sel && 'is-picked') },
				h('div', { className: 'obc-cg__exhead' },
					h('label', { className: 'obc-cg__pick', title: __('Kiezen voor je training', 'online-basketball-coach') }, h('input', { type: 'checkbox', checked: sel, onChange: () => cFlip(x.id) })),
					h('span', { className: 'obc-cg__extitle' }, kern && h('span', { className: 'obc-cg__label' }, __('Kernoefening', 'online-basketball-coach') + ' · ' + LRN_PH[m.phase]), h('strong', null, x.title,
						cIn(x.id).map((n) => h('span', { key: n, className: 'obc-cg__intr' }, sprintf(__('in training %d', 'online-basketball-coach'), n))))),
					h('button', { type: 'button', className: 'obc-cg__see', 'aria-expanded': on, onClick: () => cTog(k) }, __('Bekijk', 'online-basketball-coach'), ' ', cChev(on))),
				on && h('div', { className: 'obc-cg__body' },
					exPlain(x.goal) && h('p', null, exPlain(x.goal)),
					h(Btn, { size: 'sm', onClick: () => goalWin(x.id) }, __('Oefening openen', 'online-basketball-coach') + ' ›'))); };
		const cT = cWk.length ? cWk[Math.min(cDay, cWk.length - 1)] : null;
		// Training 1 practises the exercises the coach ticked (in the order of step 4); minutes shared out again.
		const cTr = cT && (cT.kind && cT.kind.type === 'learn' ? (() => {
			const px = cPx(cT), b = cT.blocks[px] || { items: [] }, total = b.items.reduce((n, it) => n + (it.minutes || 0), 0);
			const chosen = cAll.filter((r) => !cT.blocks.some((x, i) => i !== px && x.items.some((it) => it.exercise_id === r.x.id)));
			if (!chosen.length) return cT;
			const per = Math.max(5, Math.round(total / chosen.length / 5) * 5);
			const items = chosen.map((r, i) => { const was = b.items.find((it) => it.exercise_id === r.x.id);
				return was ? Object.assign({}, was, { minutes: i === chosen.length - 1 ? Math.max(5, total - per * i) : per }) : { exercise_id: r.x.id, title: r.x.title, minutes: i === chosen.length - 1 ? Math.max(5, total - per * i) : per, note: '' }; });
			return Object.assign({}, cT, { blocks: cT.blocks.map((x, i) => (i === px ? Object.assign({}, x, { items }) : x)) });
		})() : cT);
		const cGiven = cT && (cT.existing || []).find((x) => x.status === 'given');
		const cTake = () => { try { window.sessionStorage.setItem(TR_NEW, JSON.stringify({ team: wkc.team, date: cTr.date, blocks: cTr.blocks, title: cTr.title, label: sprintf(__('Uit de weekplanning: %s', 'online-basketball-coach'), cTr.title) })); } catch (e) { /* private mode */ } go('trainingen'); };
		const cWeekBody = cTr && h('div', { className: 'obc-stack obc-wp__tr' },
			cWk.length > 1 && h('div', { className: 'obc-seg', role: 'radiogroup', 'aria-label': __('Trainingsdag', 'online-basketball-coach') }, cWk.map((x, i) => h('button', { key: i, type: 'button', role: 'radio', 'aria-checked': x === cT, className: cx('obc-seg__btn', x === cT && 'is-active'), onClick: () => setCDay(i) },
				xtDay(x).split(' · ')[0], x.kind && x.kind.n ? ' · ' + sprintf(__('Training %d', 'online-basketball-coach'), x.kind.n) : '', (x.existing || []).some((e) => e.status === 'given') ? ' ✓' : ''))),
			cT.kind && h('div', { className: cx('obc-wp__kind', 'is-' + cT.kind.type) },
				h('span', { className: 'obc-wp__kindlabel' }, cT.kind.n ? sprintf(__('Training %1$d · %2$s', 'online-basketball-coach'), cT.kind.n, cT.kind.label) : cT.kind.label),
				h('span', { className: 'obc-small' }, cT.kind.type === 'learn' ? __('De oefeningen die je bij stap 4 aanvinkte, met een spelvorm ervoor en erna.', 'online-basketball-coach')
					: cT.kind.n === 2 ? __('Hetzelfde leerdoel als training 1, nu in wedstrijdgerichte spelvormen van klein naar groot. Spelers kiezen zelf; jij kijkt en stelt de coachvraag.', 'online-basketball-coach')
						: __('Vooral spelvormen op dit leerdoel. Spelers kiezen zelf; jij kijkt en stelt de coachvraag.', 'online-basketball-coach'))),
			h('p', { style: { margin: 0 } }, h('strong', null, cTr.title), h('span', { className: 'obc-muted obc-small' }, ' · ' + [cTr.date ? trDate(cTr.date) : null, xtDay(cTr)].filter(Boolean).join(' · '))),
			h(XtTable, { t: cTr, links: true }),
			(cT.existing || []).length > 0 && h('p', { className: cx('obc-small', 'obc-wp__have', cGiven && 'is-given'), style: { margin: 0 } },
				cGiven ? __('Gegeven:', 'online-basketball-coach') : __('Op deze dag staat al een training:', 'online-basketball-coach'), ' ',
				cT.existing.map((x, i) => h(Fragment, { key: x.id }, i > 0 && ', ', h('a', { href: '#/trainingen/' + x.id }, x.title || __('Training', 'online-basketball-coach'))))),
			wkS.data.can_take && wkc.mine && !cGiven ? h('div', null, h(Btn, { kind: (cT.existing || []).length ? 'secondary' : 'primary', onClick: cTake }, cTr.date ? sprintf(__('Training maken op %s', 'online-basketball-coach'), trDate(cTr.date)) : __('Training maken', 'online-basketball-coach')),
				h('p', { className: 'obc-muted obc-small', style: { margin: '6px 0 0' } }, __('Daarna kun je de training nog aanpassen onder Trainingen.', 'online-basketball-coach')))
				: !wkc.mine && !cGiven && h('p', { className: 'obc-muted obc-small', style: { margin: 0 } }, __('Een training maken kan de trainer van dit team.', 'online-basketball-coach')));
		const cStep = (n, title, sub, body) => h('section', { className: 'obc-cg__step' },
			h('span', { className: 'obc-cg__num', 'aria-hidden': true }, n),
			h('div', { className: 'obc-cg__stepbody' }, h('div', { className: 'obc-cg__steptop' }, h('h3', null, title), sub && h('span', { className: 'obc-cg__sub' }, sub)), body));
		const cMore = cOpen === 'other' || cRest.length <= 4;
		const coachView = goalObj && h('div', { className: 'obc-cg' },
			h('nav', { className: 'obc-lrv-crumbs', 'aria-label': __('Waar je bent', 'online-basketball-coach') },
				h('a', { className: 'obc-linkbtn obc-lrv-crumbs__from', href: origin ? origin.h : '#/dashboard', onClick: (e) => { e.preventDefault(); if (origin) navBack(origin); else go('dashboard'); } }, '← ' + (origin ? origin.label : __('Weekplanning', 'online-basketball-coach'))),
				h('span', { className: 'obc-cg__where' }, sprintf(__('Leerlijn %s', 'online-basketball-coach'), a) + (th ? ' › ' + th.name : ''))),
			h('header', { className: 'obc-cg__head' }, h('h2', null, goalObj.name),
				h('ol', { className: 'obc-cg__flow' }, [__('Spelprincipe', 'online-basketball-coach'), __('Beheersingsdoel', 'online-basketball-coach'), __('Vaardigheden', 'online-basketball-coach'), __('Oefeningen', 'online-basketball-coach'), __('Jouw training', 'online-basketball-coach')].map((t, k) => h('li', { key: k }, h('span', null, k + 1), t)))),
			h('div', { className: 'obc-cg__route' },
				cStep(1, __('Spelmoment en spelprincipe', 'online-basketball-coach'), __('Waar gaat het om in de wedstrijd?', 'online-basketball-coach'), prins.length ? prins.map((p) => { const rules = forAge(p.alsdan), qq = forAge(p.vraag);
					return h('div', { key: p.id, className: 'obc-cg__prin' },
						h('p', { className: 'obc-cg__pname' }, h('span', { className: 'obc-cg__mom' }, momName(p.moment)), p.name),
						p.coach && h('p', null, p.coach),
						rules.length > 0 && h('ul', { className: 'obc-cg__rules' }, rules.map((r, k) => h('li', { key: k }, adLine(r)))),
						qq.length > 0 && h('p', { className: 'obc-cg__q' }, h('strong', null, __('Coachvraag', 'online-basketball-coach') + ' '), qq.map((x) => '“' + x.tekst + '”').join(' '))); })
					: h('p', { className: 'obc-muted' }, __('Bij dit leerdoel hoort nog geen spelprincipe.', 'online-basketball-coach'))),
				cStep(2, __('Beheersingsdoel', 'online-basketball-coach'), __('Wat moeten mijn spelers kunnen?', 'online-basketball-coach'), h(Fragment, null,
					h('p', { className: 'obc-cg__goal' }, goalObj.desc || h('span', { className: 'obc-muted' }, __('Nog geen beschrijving.', 'online-basketball-coach'))),
					cLook.length > 0 && h('div', null, h('span', { className: 'obc-cg__label' }, __('Dit zie je als het lukt', 'online-basketball-coach')), h('ul', { className: 'obc-cg__look' }, cLook.map((t, k) => h('li', { key: k }, t)))))),
				cStep(3, __('Vaardigheden', 'online-basketball-coach'), sprintf(__('Wat hoort hierbij bij %s?', 'online-basketball-coach'), a), h(Fragment, null,
					h('div', { className: 'obc-cg__card' }, goalSkills.slice().sort((x, y) => (LRN_PHO[x.ages[a]] || 9) - (LRN_PHO[y.ages[a]] || 9)).map((k) => { const key = 'sk' + k.code, on = cOpen === key, media = k.media || [];
						return h('div', { key, className: cx('obc-cg__row', on && 'is-on') },
							h('button', { type: 'button', className: 'obc-cg__rowhead', 'aria-expanded': on, onClick: () => cTog(key) },
								h('span', { className: 'obc-cg__name obc-cg__name--skill' }, k.name), h('span', { className: 'obc-cg__phase obc-cg__phase--' + k.ages[a] }, LRN_PH[k.ages[a]]), cChev(on)),
							on && h('div', { className: 'obc-cg__body' },
								(k.desc || k.teach || k.club_add) ? h(LrnSkillText, { skill: k }) : h('p', { className: 'obc-muted' }, __('Nog geen uitleg bij deze vaardigheid.', 'online-basketball-coach')),
								media.length > 0 && h(SkillMediaList, { media }))); })),
					h(LrnTeamProgress, { ctx, teams: cTeams, goal: goalObj.code, compact: true }))),
				cStep(4, __('Oefeningen', 'online-basketball-coach'), cWkKern.length ? __('De kernoefeningen komen in training 1. Wissel gerust.', 'online-basketball-coach') : __('Vink aan wat je wilt doen', 'online-basketball-coach'), !ex.data ? h(Loading) : !allMatches0.length ? h('p', { className: 'obc-muted' }, __('Nog geen oefening bij dit leerdoel.', 'online-basketball-coach')) : h(Fragment, null,
					cKern.length > 0 && h('div', { className: 'obc-cg__exlist' }, cKern.map((r) => cExPick(r, true))),
					cRest.length > 0 && h('div', { className: 'obc-cg__exlist' },
						h('span', { className: 'obc-cg__label' }, __('Overige oefeningen', 'online-basketball-coach')),
						(cMore ? cRest : cRest.slice(0, 4)).map((r) => cExPick(r, false)),
						!cMore && h('button', { type: 'button', className: 'obc-linkbtn', onClick: () => setCOpen('other') }, sprintf(__('Toon alle %d oefeningen', 'online-basketball-coach'), cRest.length))))),
				cWeekBody ? cStep(5, __('Jouw training', 'online-basketball-coach'), __('Het voorstel voor deze week, met de oefeningen die je hierboven koos', 'online-basketball-coach'), cWeekBody) :
				cStep(5, __('Jouw training', 'online-basketball-coach'), cAll.length ? plural(cAll.length, __('%d oefening gekozen', 'online-basketball-coach'), __('%d oefeningen gekozen', 'online-basketball-coach')) : __('Nog niets gekozen', 'online-basketball-coach'), h(Fragment, null,
					cAll.length > 0 ? h('ol', { className: 'obc-cg__chosen' }, cAll.map((r) => h('li', { key: r.x.id }, r.x.title, h('button', { type: 'button', className: 'obc-cg__del', title: __('Weghalen', 'online-basketball-coach'), onClick: () => cFlip(r.x.id) }, '×'))))
						: h('p', { className: 'obc-muted' }, __('Vink bij stap 4 de oefeningen aan die je wilt doen.', 'online-basketball-coach')),
					cTeams.length > 0 ? h('div', null, h(Btn, { kind: 'primary', disabled: !cAll.length, onClick: cMake }, __('Training maken met deze oefeningen', 'online-basketball-coach')),
						h('p', { className: 'obc-muted obc-small', style: { margin: '6px 0 0' } }, __('Ze komen in het blok Kern. Datum, volgorde en minuten kies je daarna.', 'online-basketball-coach')))
						: h('p', { className: 'obc-muted obc-small' }, sprintf(__('Je traint geen team van %s, dus je kunt hier geen training maken.', 'online-basketball-coach'), a))))));

		if (exId && showDetail && ex.data) return h(Page, { title: __('Leerlijn', 'online-basketball-coach'), hideTitle: true }, h(LrnExWindow, Object.assign({ key: 'g' + exId, ctx, d: ex.data, age: a }, goalWinProps())));
		if (exWin && ex.data) return h(Page, { title: __('Leerlijn', 'online-basketball-coach'), hideTitle: true }, h(LrnExWindow, Object.assign({ key: 'w', ctx, d: ex.data, age: a, onClose: () => setExWin(null) }, exWin)));
		return h(Page, { title: __('Leerlijn', 'online-basketball-coach'), hideTitle: true }, h('div', { className: 'obc-lrn obc-lrn--v2' },
			!showDetail && h('div', { className: 'obc-lrn__top' },
				h('div', { className: 'obc-blockhead obc-lrvhead' },
					h(BlockCourt),
					h('div', { className: 'obc-blockhead__top' }, (allAges ? vNum : a) && h('span', { className: 'obc-blockhead__no' }, allAges ? vNum : a), h('h2', { className: 'obc-lrvhead__title' }, __('Leerlijn', 'online-basketball-coach'))),
					allAges ? h('p', { className: 'obc-blockhead__focus' }, [__('Alle leeftijden', 'online-basketball-coach'), vMonth].filter(Boolean).join(' • '), h('span', { className: 'obc-op__sep', 'aria-hidden': true }, ' / '), sprintf(__('%1$d leerdoelen in %2$d thema\'s', 'online-basketball-coach'), L.goals.length, L.themes.filter((t) => L.goals.some((g) => g.theme === t.code)).length))
						: accent && h('p', { className: 'obc-blockhead__focus' }, accent)),
				!allAges && h('div', { className: 'obc-lrv__agebar' },
					ages,
					L.teams.length > 0 && h('span', { className: 'obc-lrv__teams' }, L.teams.length > 1 ? __('Je teams', 'online-basketball-coach') : __('Je team', 'online-basketball-coach'), L.teams.map((t) => h('button', { key: t.id, type: 'button', className: 'obc-lrv__team', onClick: () => setAge(t.age), title: sprintf(__('Leerlijn %s tonen', 'online-basketball-coach'), t.age) }, t.name + ' (' + t.age + ')')))),
				),
			showDetail ? (coach ? coachView : detailView) : overview));
	}

	/** Leerlijn beheren → Voordrachten: own skills clubs nominated for the standard. */
	/** Leerlijn beheren → Oefeningen: placement of the exercises, onlinebasketballcoach.nl counting or not, resetting a club's bank. */
	/** Leerlijn beheren → Coachkaart: the fixed texts of the coach card per age (platform administrator). */
	function LrnCoachTab() {
		const [s, , set] = useLoad(() => api('/leerlijn/beheer/coachkaart'), []);
		const [age, setAge] = useState('U12');
		const [f, setF] = useState(null);
		const [busy, setBusy] = useState(false);
		const [err, setErr] = useState(null);
		const [note, setNote] = useState(null);
		useEffect(() => { if (s.data) setF(JSON.parse(JSON.stringify(s.data.ages[age].texts))); }, [s.data, age]);
		const d = s.data;
		if (s.error) return h(ErrorNote, { error: s.error });
		if (!d || !f) return h(Loading);
		const put = (texts) => { setBusy(true); setErr(null); setNote(null); return api('/leerlijn/beheer/coachkaart', { method: 'PUT', data: { age, texts } }).then((r) => { set(r); setNote(texts ? __('Opgeslagen. De coachkaarten gebruiken de nieuwe teksten.', 'online-basketball-coach') : __('De teksten van de plugin staan er weer.', 'online-basketball-coach')); }, setErr).finally(() => setBusy(false)); };
		const upd = (path, v) => setF((o) => { const n = JSON.parse(JSON.stringify(o)); let x = n; for (let i = 0; i < path.length - 1; i++) x = x[path[i]]; x[path[path.length - 1]] = v; return n; });
		const area = (label, path, rows) => h(Field, { key: path.join('.'), label }, h('textarea', { className: 'obc-input', rows: rows || 2, value: path.reduce((x, k) => x[k], f), onChange: (e) => upd(path, e.target.value) }));
		return h('div', { className: 'obc-stack' },
			h('p', { className: 'obc-hint', style: { margin: 0 } }, __('De vaste teksten van de coachkaart per leeftijd: hoe je deze leeftijd coacht, wat de coach in iedere training doet en per blok een doel in de woorden van de speler. Het voorbeeld van een vaardigheid komt vanzelf uit de leerdoelen van het blok. Wijzigingen gelden direct voor alle coaches.', 'online-basketball-coach')),
			h(ErrorNote, { error: err, onClose: () => setErr(null) }),
			note && h(Alert, { tone: 'success' }, note),
			h('div', { className: 'obc-inline', style: { flexWrap: 'wrap', gap: '6px' } }, LRN_AGES.map((a) => h('button', { key: a, type: 'button', className: cx('obc-exage', a === age && 'is-on'), 'aria-pressed': a === age, onClick: () => { setAge(a); setNote(null); } }, a + (d.ages[a].own ? ' •' : '')))),
			d.ages[age].own && h('span', { className: 'obc-muted obc-small' }, __('• aangepast: deze leeftijd wijkt af van de teksten in de plugin.', 'online-basketball-coach')),
			h(Card, { title: sprintf(__('Coachkaart %s', 'online-basketball-coach'), age) },
				h('div', { className: 'obc-stack' },
					area(__('Zo coach je deze leeftijd', 'online-basketball-coach'), ['intro']),
					h('div', { className: 'obc-excard-f__vars' }, area(__('Wel', 'online-basketball-coach'), ['wel']), area(__('Nog niet', 'online-basketball-coach'), ['niet'])),
					h('h3', { className: 'obc-dialog__label' }, __('Iedere training: wat doet de coach?', 'online-basketball-coach')),
					CC_ROWS.map(([k, l]) => area(l, ['rows', k])),
					area(__('Bijsturen (bij het voorbeeld van een vaardigheid)', 'online-basketball-coach'), ['bijsturen']),
					h('h3', { className: 'obc-dialog__label' }, __('Doelen in de woorden van de speler, per blok', 'online-basketball-coach')),
					CC_PILLARS.map(([k, l]) => h('fieldset', { key: k, className: 'obc-cc-edit__pillar' }, h('legend', null, l),
						h('div', { className: 'obc-cc-edit__ik' }, [0, 1, 2, 3].map((i) => h('input', { key: i, className: 'obc-input', maxLength: 200, value: f.ik[k][i] || '', placeholder: sprintf(__('Blok %d', 'online-basketball-coach'), i + 1), 'aria-label': sprintf(__('%1$s, blok %2$d', 'online-basketball-coach'), l, i + 1), onChange: (e) => upd(['ik', k, i], e.target.value) }))))),
					h('div', { className: 'obc-inline', style: { gap: '8px', flexWrap: 'wrap' } },
						h(Btn, { kind: 'primary', disabled: busy, onClick: () => put(f) }, __('Opslaan', 'online-basketball-coach')),
						d.ages[age].own && h(Btn, { kind: 'ghost', disabled: busy, onClick: () => window.confirm(sprintf(__('De teksten van %s terugzetten naar die van de plugin?', 'online-basketball-coach'), age)) && put(null) }, __('Teksten van de plugin terugzetten', 'online-basketball-coach'))))));
	}

	const LRN_NEXT = { '': 'A', A: 'T', T: 'V', V: '' };
	const clone = (x) => JSON.parse(JSON.stringify(x));
	/** A goal's phase per age: the least advanced phase of its skills (as on the server). */
	const lrnGoalAges = (d, code) => {
		const out = {};
		LRN_AGES.forEach((a) => {
			const ph = d.skills.filter((s) => s.goal === code && s.ages && s.ages[a]).map((s) => s.ages[a]);
			out[a] = ph.length ? ph.sort((x, y) => 'ATV'.indexOf(x) - 'ATV'.indexOf(y))[0] : null;
		});
		return out;
	};
	/** What changes for coaches compared with the published version (same as Leerlijn::diff on the server). */
	const lrnDiff = (pub, d) => {
		const out = [];
		[['goals', 'code'], ['skills', 'code'], ['principles', 'id']].forEach(([set, key]) => {
			const a = Object.fromEntries((pub[set] || []).map((x) => [String(x[key]), x]));
			const b = Object.fromEntries((d[set] || []).map((x) => [String(x[key]), set === 'goals' ? Object.assign({}, x, { ages: lrnGoalAges(d, x.code) }) : x]));
			Object.keys(b).forEach((k) => {
				const x = b[k];
				if (!a[k]) { out.push({ set, code: k, name: x.name, what: 'new' }); return; }
				if (a[k].name !== x.name) out.push({ set, code: k, name: x.name, what: 'name', old: a[k].name });
				if (set !== 'principles' && ((a[k].desc || '') !== (x.desc || '') || (set === 'skills' && (a[k].teach || '') !== (x.teach || '')) || (set === 'goals' && ((a[k].look || '') !== (x.look || '') || JSON.stringify(a[k].accent || {}) !== JSON.stringify(x.accent || {}))))) out.push({ set, code: k, name: x.name, what: 'desc' });
				if (set === 'goals' && a[k].theme !== x.theme) out.push({ set, code: k, name: x.name, what: 'theme', old: a[k].theme, now: x.theme });
				if (set === 'skills' && a[k].goal !== x.goal) out.push({ set, code: k, name: x.name, what: 'goal', old: a[k].goal, now: x.goal });
				if (set === 'skills' && lrnLinks(a[k]) !== lrnLinks(x)) out.push({ set, code: k, name: x.name, what: 'links' });
				if (set === 'principles' && lrnTexts(a[k]) !== lrnTexts(x)) out.push({ set, code: k, name: x.name, what: 'texts' });
				LRN_AGES.forEach((age) => {
					const p = (a[k].ages || {})[age] || null; const q = (x.ages || {})[age] || null;
					if (p !== q) out.push({ set, code: k, name: x.name, what: 'phase', age, old: p, now: q });
				});
			});
			Object.keys(a).filter((k) => !b[k]).forEach((k) => out.push({ set, code: k, name: a[k].name, what: 'gone' }));
		});
		return out;
	};
	const lrnIds = (v) => String(v || '').split(',').map((x) => parseInt(x, 10)).filter((x, i, all) => x > 0 && all.indexOf(x) === i);
	const lrnLinks = (k) => lrnIds(k.pr).join(',') + '|' + lrnIds(k.kern).filter((x) => lrnIds(k.pr).indexOf(x) >= 0).join(',') + '|' + (k.basis && !lrnIds(k.pr).length ? 'b' : '');
	// An Als-dan rule as one sentence: als is a subordinate clause without "Als", dan a main clause without "dan".
	const adPart = (t) => { const v = String(t || '').trim().replace(/[.!]+$/, ''); return /^[A-Z][a-z]/.test(v) ? v.charAt(0).toLowerCase() + v.slice(1) : v; };
	const adLine = (r) => { const a = adPart(r.als).replace(/^als\s+/i, ''), d = adPart(r.dan).replace(/^dan\s+/i, ''); return __('Als', 'online-basketball-coach') + ' ' + a + (d ? ', ' + __('dan', 'online-basketball-coach') + ' ' + d : '') + (/[?!]$/.test(d || a) ? '' : '.'); };
	const lrnTexts = (p) => JSON.stringify([p.coach || '', p.alsdan || [], p.vraag || [], p.situatie || []]);
	const lrnPad = (n, w) => String(n).padStart(w, '0');
	const lrnMax = (codes, re) => codes.reduce((m, c) => { const x = re.exec(c || ''); return x ? Math.max(m, parseInt(x[1], 10)) : m; }, 0);

	// One skill with its phase; with an explanation it opens to show it.
	function LrnSkillLine({ skill }) {
		const line = h(Fragment, null, lrnDot(skill.phase), h('span', { className: skill.archived ? 'obc-muted' : undefined, title: skill.archived ? __('Gearchiveerd: staat niet meer in de leerlijn', 'online-basketball-coach') : undefined }, skill.name), skill.phase && h('span', { className: 'obc-muted' }, LRN_PH[skill.phase]));
		if (!skill.desc && !skill.teach && !skill.club_add) return h('div', { className: 'obc-skillline' }, line);
		return h('details', { className: 'obc-skillline' },
			h('summary', { title: __('Uitleg tonen', 'online-basketball-coach') }, line, h('span', { className: 'obc-skillline__more' }, __('uitleg', 'online-basketball-coach'))),
			h(LrnSkillText, { skill }));
	}

	// A leerlijn skill's explanation for trainers: what it is, and the coaching points (one per line).
	/**
	 * The platform administrator edits a skill of the leerlijn from the Leerlijn screen: what it is, how to teach it,
	 * and images and video links. Saved straight into the published leerlijn (for every club).
	 */
	function LrnSkillEdit({ ctx, skill, onSaved, onClose, path: at }) {
		const ages0 = Object.fromEntries(LRN_AGES.map((a) => [a, (skill.ages || {})[a] || '']));
		const [f, setF] = useState({ desc: skill.desc || '', teach: skill.teach || '', ages: ages0 });
		const [busy, setBusy] = useState(false);
		const [err, setErr] = useState(null);
		const path = at || '/leerlijn/skills/' + skill.code;
		const go = (p) => { setBusy(true); return p.then((r) => { setBusy(false); setErr(null); onSaved(r.skill, r.raw); return r; }, (e) => { setBusy(false); setErr(e); throw e; }); };
		const media = (sub, method, data) => go(docReq(ctx, path + '/media' + sub, method, data));
		const link = useState('');
		const agesDirty = LRN_AGES.some((a) => f.ages[a] !== ages0[a]);
		const noPhase = !LRN_AGES.some((a) => f.ages[a]);
		const dirty = f.desc !== (skill.desc || '') || f.teach !== (skill.teach || '') || agesDirty;
		// Images and added videos are saved at once; Opslaan also adds a pasted link that was not added yet.
		const save = () => {
			const u = link[0].trim();
			const first = u ? media('', 'POST', { url: u }).then(() => link[1]('')) : Promise.resolve();
			const data = { desc: f.desc, teach: f.teach };
			if (agesDirty) data.ages = f.ages;
			first.then(() => (dirty ? go(api(ctx.base + path, { method: 'PUT', data })) : null)).then(onClose, () => {});
		};
		return h(Dialog, {
			title: skill.name, eyebrow: __('Vaardigheid bewerken', 'online-basketball-coach'), onClose,
			foot: h(Fragment, null,
				h('span', { className: 'obc-muted obc-small', style: { marginRight: 'auto' } }, __('Komt in het concept; coaches zien het na publiceren.', 'online-basketball-coach')),
				h(Btn, { kind: 'ghost', onClick: onClose }, dirty ? __('Annuleren', 'online-basketball-coach') : __('Sluiten', 'online-basketball-coach')),
				h(Btn, { kind: 'primary', disabled: busy || noPhase, onClick: save }, __('Opslaan', 'online-basketball-coach'))),
		},
			h('div', { className: 'obc-dialog__body' },
				h('div', { style: { display: 'flex', flexDirection: 'column', gap: '16px', minWidth: 0 } },
				err && h(ErrorNote, { error: err }),
				h('div', { className: 'obc-lrs-ph' },
					h('span', { className: 'obc-field__label' }, __('Fase per leeftijd', 'online-basketball-coach')),
					h('div', { className: 'obc-lrs-ph__grid' }, LRN_AGES.map((a) => h('label', { key: a, className: cx('obc-lrs-ph__age', f.ages[a] && 'obc-lrn-dot--' + f.ages[a]) },
						h('span', null, a),
						h('select', { className: 'obc-input', value: f.ages[a], onChange: (e) => setF(Object.assign({}, f, { ages: Object.assign({}, f.ages, { [a]: e.target.value }) })) },
							h('option', { value: '' }, '–'), ['A', 'T', 'V'].map((p) => h('option', { key: p, value: p }, LRN_PH[p])))))),
					h('span', { className: cx('obc-small', !noPhase && 'obc-muted'), style: noPhase ? { color: '#b42318', fontWeight: 600 } : undefined }, noPhase ? __('Kies bij minstens één leeftijd een fase.', 'online-basketball-coach') : __('– = niet bij deze leeftijd. De fase van het leerdoel is per leeftijd de laagste fase van zijn vaardigheden.', 'online-basketball-coach'))),
				h(Field, { label: __('Wat is het', 'online-basketball-coach') }, h('textarea', { className: 'obc-input', rows: 3, maxLength: 600, value: f.desc, onChange: (e) => setF(Object.assign({}, f, { desc: e.target.value })) })),
				h(Field, { label: __('Zo leer je het aan (één punt per regel)', 'online-basketball-coach') }, h('textarea', { className: 'obc-input', rows: 6, maxLength: 1200, value: f.teach, onChange: (e) => setF(Object.assign({}, f, { teach: e.target.value })) }))),
				h('section', { className: 'obc-lrs-edit', style: { display: 'flex', flexDirection: 'column', gap: '10px', minWidth: 0 } },
					h('h3', { className: 'obc-dialog__label' }, __('Afbeeldingen en video’s', 'online-basketball-coach')),
					h(SkillMediaList, { media: skill.media || [], link, busy, onError: setErr, onAdd: (d) => media('', 'POST', d), onRemove: (n) => media('/' + n, 'DELETE'), onMove: (n, pos) => media('/' + n, 'PATCH', { position: pos }) }))));
	}

	/**
	 * Leerlijn beheren → Vaardigheden: every skill of the concept in one list, to search, filter and edit (phases,
	 * explanation, images, videos). Each change is saved in the concept at once; coaches see it after publishing.
	 * onRaw gets the stored skill, to keep the working copy of the concept in step. ro: no concept yet (read only).
	 */
	function LrnSkillsTab({ onRaw, ro, ver, open }) {
		const [s, , set] = useLoad(() => api('/leerlijn/beheer/vaardigheden'), [ver]);
		const [q, setQ] = useState('');
		const [theme, setTheme] = useState('');
		const [age, setAge] = useState('');
		const [miss, setMiss] = useState('');
		const [phase, setPhase] = useState('');
		const [edit, setEdit] = useState(open || null);
		const [bank, setBank] = useState({ busy: false, note: null, err: null });
		if (s.error) return h(ErrorNote, { error: s.error });
		if (!s.data) return h(Loading);
		const D = s.data;
		const goal = Object.fromEntries(D.goals.map((g) => [g.code, g]));
		const tname = Object.fromEntries(D.themes.map((t) => [t.code, t.name]));
		const lc = (v) => String(v || '').toLowerCase();
		const MISS = [['', __('Alles', 'online-basketball-coach')], ['desc', __('Zonder “Wat is het”', 'online-basketball-coach')], ['teach', __('Zonder “Zo leer je het aan”', 'online-basketball-coach')], ['media', __('Zonder afbeelding of video', 'online-basketball-coach')]];
		const rows = D.skills.filter((k) => {
			const g = goal[k.goal] || {};
			if (theme && g.theme !== theme) return false;
			if (age && !(k.ages || {})[age]) return false;
			// With an age: the phase in that age; without: in any age.
			if (phase && !(age ? (k.ages || {})[age] === phase : Object.values(k.ages || {}).indexOf(phase) >= 0)) return false;
			if (miss === 'desc' && k.desc) return false;
			if (miss === 'teach' && k.teach) return false;
			if (miss === 'media' && (k.media || []).length) return false;
			return !q || lc(k.name + ' ' + k.code + ' ' + (g.name || '')).indexOf(lc(q)) >= 0;
		});
		const cur = edit && !ro ? D.skills.find((k) => k.code === edit) : null;
		const saved = (k, raw) => { set(Object.assign({}, D, { skills: D.skills.map((x) => (x.code === k.code ? k : x)) })); if (raw && onRaw) onRaw(raw); };
		// The images and video links of the skill bank that ships with the plugin, onto the matching skills.
		const fromBank = () => {
			if (!window.confirm(__('Afbeeldingen en videolinks uit de vaardighedenbank van Online Basketball Coach overnemen bij de passende vaardigheden? Wat er al staat blijft staan; niets wordt dubbel toegevoegd. Het komt in het concept; coaches zien het na publiceren.', 'online-basketball-coach'))) return;
			setBank({ busy: true, note: null, err: null });
			api('/leerlijn/beheer/vaardigheden/uit-bank', { method: 'POST' }).then((r) => {
				set(Object.assign({}, D, { themes: r.themes, goals: r.goals, skills: r.skills }));
				const note = r.changed ? sprintf(__('%1$d afbeeldingen en %2$d videolinks toegevoegd bij %3$d vaardigheden.', 'online-basketball-coach'), r.images, r.videos, r.changed) : __('Alles uit de vaardighedenbank stond er al bij.', 'online-basketball-coach');
				setBank({ busy: false, note, err: null });
				if (onRaw) (r.raw || []).forEach(onRaw);
			}, (e) => setBank({ busy: false, note: null, err: e }));
		};
		const yes = (v, label) => h('span', { className: cx('obc-lrsk__mark', v ? 'is-yes' : 'is-no'), title: label + ': ' + (v ? __('ingevuld', 'online-basketball-coach') : __('nog leeg', 'online-basketball-coach')) }, v ? '✓' : '–');
		return h('div', { className: 'obc-lrsk' },
			cur && h(LrnSkillEdit, { ctx: { base: '' }, path: '/leerlijn/beheer/vaardigheden/' + cur.code, skill: cur, onSaved: saved, onClose: () => setEdit(null) }),
			h('p', { className: 'obc-muted', style: { margin: 0 } }, ro
				? __('Alle vaardigheden van de gepubliceerde leerlijn. Om ze te bewerken maak je eerst een concept.', 'online-basketball-coach')
				: __('Alle vaardigheden van het concept. Klik op een vaardigheid om de fasen, de uitleg, afbeeldingen en video’s aan te passen. Elke wijziging wordt meteen in het concept bewaard; coaches zien het pas na publiceren. Naam en leerdoel pas je aan op het tabblad Thema’s en leerdoelen.', 'online-basketball-coach')),
			h('div', { className: 'obc-lrsk__bar' },
				h('input', { className: 'obc-input', type: 'search', value: q, placeholder: __('Zoek op naam, code of leerdoel', 'online-basketball-coach'), 'aria-label': __('Zoeken', 'online-basketball-coach'), onChange: (e) => setQ(e.target.value) }),
				h('select', { className: 'obc-input', value: theme, 'aria-label': __('Thema', 'online-basketball-coach'), onChange: (e) => setTheme(e.target.value) }, h('option', { value: '' }, __('Alle thema’s', 'online-basketball-coach')), D.themes.map((t) => h('option', { key: t.code, value: t.code }, t.name))),
				h('select', { className: 'obc-input', value: age, 'aria-label': __('Leeftijd', 'online-basketball-coach'), onChange: (e) => setAge(e.target.value) }, h('option', { value: '' }, __('Alle leeftijden', 'online-basketball-coach')), LRN_AGES.map((a) => h('option', { key: a, value: a }, a))),
				h('select', { className: 'obc-input', value: phase, 'aria-label': __('Fase', 'online-basketball-coach'), title: age ? sprintf(__('Fase in %s', 'online-basketball-coach'), age) : __('Fase in een van de leeftijden', 'online-basketball-coach'), onChange: (e) => setPhase(e.target.value) },
					h('option', { value: '' }, __('Alle fasen', 'online-basketball-coach')), [['A', __('Aanleren', 'online-basketball-coach')], ['T', __('Toepassen', 'online-basketball-coach')], ['V', __('Verbeteren', 'online-basketball-coach')]].map(([v, l]) => h('option', { key: v, value: v }, (age ? age + ': ' : '') + l))),
				h('select', { className: 'obc-input', value: miss, 'aria-label': __('Wat ontbreekt', 'online-basketball-coach'), onChange: (e) => setMiss(e.target.value) }, MISS.map(([v, l]) => h('option', { key: v, value: v }, l))),
				h('span', { className: 'obc-muted obc-small' }, sprintf(__('%1$d van %2$d', 'online-basketball-coach'), rows.length, D.skills.length)),
				h('span', { className: 'obc-lrsk__btns' },
					h(Btn, { size: 'sm', kind: 'ghost', disabled: bank.busy || ro, onClick: fromBank }, __('Beeld uit de vaardighedenbank overnemen', 'online-basketball-coach')),
					bank.busy && h('span', { className: 'obc-muted obc-small' }, typeof bank.busy === 'string' ? bank.busy : __('Bezig…', 'online-basketball-coach')))),
			bank.err && h(ErrorNote, { error: bank.err }),
			bank.note && h(Alert, { tone: 'ok', onClose: () => setBank(Object.assign({}, bank, { note: null })) }, bank.note),
			h('div', { className: 'obc-tablewrap' }, h('table', { className: 'obc-table obc-lrsk__table' },
				h('thead', null, h('tr', null,
					h('th', { scope: 'col' }, __('Vaardigheid', 'online-basketball-coach')), h('th', { scope: 'col' }, __('Leerdoel', 'online-basketball-coach')), h('th', { scope: 'col' }, __('Fasen', 'online-basketball-coach')),
					h('th', { scope: 'col', className: 'is-c' }, __('Wat is het', 'online-basketball-coach')), h('th', { scope: 'col', className: 'is-c' }, __('Aanleren', 'online-basketball-coach')), h('th', { scope: 'col', className: 'is-c' }, __('Beeld', 'online-basketball-coach')))),
				h('tbody', null, rows.length === 0
					? h('tr', null, h('td', { colSpan: 6, className: 'obc-muted' }, __('Geen vaardigheden die hierbij passen.', 'online-basketball-coach')))
					: rows.map((k) => {
						const g = goal[k.goal] || {}; const n = (k.media || []).length;
						return h('tr', ro ? { key: k.code } : { key: k.code, className: 'obc-lrsk__row', tabIndex: 0, onClick: () => setEdit(k.code), onKeyDown: (e) => { if (e.key === 'Enter') setEdit(k.code); } },
							h('td', null, h('strong', null, k.name), h('span', { className: 'obc-muted obc-small', style: { display: 'block' } }, k.code)),
							h('td', null, g.name || '–', h('span', { className: 'obc-muted obc-small', style: { display: 'block' } }, tname[g.theme] || '')),
							h('td', null, h('span', { className: 'obc-lrsk__ph' }, LRN_AGES.map((a) => h('span', { key: a, title: a + ': ' + ((k.ages || {})[a] ? LRN_PH[k.ages[a]] : __('niet bij deze leeftijd', 'online-basketball-coach')) }, (k.ages || {})[a] ? lrnDot(k.ages[a], 18) : h('span', { className: 'obc-lrsk__none' }, '·'))))),
							h('td', { className: 'is-c' }, yes(k.desc, __('Wat is het', 'online-basketball-coach'))),
							h('td', { className: 'is-c' }, yes(k.teach, __('Zo leer je het aan', 'online-basketball-coach'))),
							h('td', { className: 'is-c' }, n ? h('span', { className: 'obc-lrsk__mark is-yes', title: sprintf(__('%d afbeeldingen en video’s', 'online-basketball-coach'), n) }, String(n)) : yes(false, __('Afbeeldingen en video’s', 'online-basketball-coach'))));
					})))));
	}

	function LrnSkillText({ skill, empty, cols }) {
		const pts = String(skill.teach || '').split('\n').map((t) => t.replace(/^\s*[-•*]\s*/, '').trim()).filter(Boolean);
		const add = null;
		if (!skill.desc && !pts.length) return empty ? h('p', { className: 'obc-muted obc-small' }, __('Nog geen uitleg bij deze vaardigheid.', 'online-basketball-coach')) : null;
		if (cols) {
			return h(Fragment, null, h('div', { className: 'obc-skilltxt obc-skilltxt--cols' },
				skill.desc && h('div', null, h('span', { className: 'obc-eyebrow' }, __('Wat is het', 'online-basketball-coach')), h('p', { className: 'obc-skilltxt__desc' }, skill.desc)),
				pts.length > 0 && h('div', { className: 'obc-skilltxt__teach' }, h('span', { className: 'obc-eyebrow' }, __('Zo leer je het aan', 'online-basketball-coach')), h('ul', null, pts.map((t, i) => h('li', { key: i }, t))))), add);
		}
		return h('div', { className: 'obc-skilltxt' },
			skill.desc && h('p', { className: 'obc-skilltxt__desc' }, skill.desc),
			pts.length > 0 && h('div', { className: 'obc-skilltxt__teach' },
				h('strong', null, __('Zo leer je het aan', 'online-basketball-coach')),
				h('ul', null, pts.map((t, i) => h('li', { key: i }, t)))),
			add);
	}

	function LrnCell({ p, onClick, disabled, label, wide }) {
		const cls = cx('obc-lrned__cell', p && 'obc-lrn-dot--' + p, !p && 'is-empty', wide && 'is-wide');
		const text = wide ? (p ? LRN_PH[p] : '–') : (p || '–');
		if (disabled || !onClick) return h('span', { className: cls, title: p ? LRN_PH[p] : __('Niet bij deze leeftijd', 'online-basketball-coach') }, text);
		return h('button', { type: 'button', className: cx(cls, 'is-btn'), onClick, title: (label ? label + ': ' : '') + (p ? LRN_PH[p] : __('niet bij deze leeftijd', 'online-basketball-coach')) + ' — ' + __('klik om te wijzigen', 'online-basketball-coach') }, text);
	}

	const LrnAgeHead = ({ extra, ages }) => h('div', { className: 'obc-lrned__agehead' }, extra || null, (ages || LRN_AGES).map((a) => h('span', { key: a }, a)));

	function LeerlijnBeheer() {
		const [s, reloadV, set] = useLoad(() => api('/leerlijn/beheer'), []);
		const [d, setD] = useState(null);
		const [dirty, setDirty] = useState(false);
		// Opened from the Leerlijn screen with a skill to edit: that skill on the Vaardigheden tab.
		const [openSkill] = useState(() => { try { const c = window.sessionStorage.getItem('obc_lrsk_open'); window.sessionStorage.removeItem('obc_lrsk_open'); return c || null; } catch (e) { return null; } });
		const [tab, setTab] = useState(openSkill ? 'vaardigheden' : 'doelen');
		const [theme, setTheme] = useState(null);
		const [goal, setGoal] = useState(null);
		const [busy, setBusy] = useState(false);
		const [err, setErr] = useState(null);
		const [note, setNote] = useState(null);
		const [merge, setMerge] = useState(null); // {goal, to}
		const [drop, setDrop] = useState(null); // {skill, to}
		const [txtOpen, setTxtOpen] = useState(null); // skill code whose explanation is open
		const [age, setAge] = useState(''); // '' = all ages, else one age to work on
		const [pOpen, setPOpen] = useState(null); // game principle whose skills and texts are open
		const data = s.data;
		const draft = data && data.draft;
		const pub = data && data.published ? data.published.data : { themes: [], goals: [], skills: [], principles: [], ages: [] };
		useEffect(() => {
			if (!data) return;
			setD(clone(draft ? draft.data : pub));
			setDirty(false);
		}, [data]);
		useEffect(() => {
			if (!dirty) return undefined;
			const warn = (e) => { e.preventDefault(); e.returnValue = ''; };
			window.addEventListener('beforeunload', warn);
			return () => window.removeEventListener('beforeunload', warn);
		}, [dirty]);

		if (s.error) return h(Page, { title: __('Leerlijn beheren', 'online-basketball-coach'), eyebrow: __('Redactie', 'online-basketball-coach') }, h(ErrorNote, { error: s.error }));
		if (!data || !d) return h(Loading);

		const ro = !draft;
		const AG = age ? [age] : LRN_AGES;
		const W = !!age;
		const gridVars = { '--lrn-n': AG.length, '--lrn-w': W ? '104px' : '30px', '--lrn-wm': W ? '92px' : '24px' };
		const usage = data.usage || { goals: {}, skills: {} };
		const upd = (fn) => { setD((prev) => { const n = clone(prev); n.moves = n.moves || { goals: {}, skills: {} }; n.moves.goals = n.moves.goals || {}; n.moves.skills = n.moves.skills || {}; fn(n); return n; }); setDirty(true); };
		const run = (p, msg) => { setBusy(true); setErr(null); setNote(null); return p.then((r) => { set(r); if (msg) setNote(typeof msg === 'function' ? msg(r) : msg); return r; }, (e) => { setErr(e); throw e; }).finally(() => setBusy(false)); };
		const save = () => run(api('/leerlijn/beheer/concept', { method: 'PUT', data: { data: d } }), __('Opgeslagen in het concept.', 'online-basketball-coach'));
		const start = () => run(api('/leerlijn/beheer/concept', { method: 'POST' }), __('Concept gemaakt. Coaches zien je wijzigingen pas na publiceren.', 'online-basketball-coach'));
		const discard = () => window.confirm(__('Het concept weggooien? Al je wijzigingen in dit concept zijn dan weg.', 'online-basketball-coach')) && run(api('/leerlijn/beheer/concept', { method: 'DELETE' }), __('Concept weggegooid.', 'online-basketball-coach'));
		const publish = () => {
			if (!window.confirm(sprintf(__('Leerlijn %s publiceren? Alle coaches zien direct de nieuwe leerlijn. De huidige versie blijft bewaard en kun je terugzetten.', 'online-basketball-coach'), d.label || ''))) return;
			const first = dirty ? api('/leerlijn/beheer/concept', { method: 'PUT', data: { data: d } }) : Promise.resolve(null);
			run(first.then(() => api('/leerlijn/beheer/publiceren', { method: 'POST' })), (r) => (r.moved ? sprintf(__('Gepubliceerd. %d oefeningen, trainingen of seizoensplanningen zijn overgezet naar het samengevoegde leerdoel of de samengevoegde vaardigheid.', 'online-basketball-coach'), r.moved) : __('Gepubliceerd. Alle coaches zien nu de nieuwe leerlijn.', 'online-basketball-coach')));
		};
		// Demo site only: every version goes and the leerlijn of the plugin is read in again.
		const fresh = () => {
			const v = window.prompt(__('Opnieuw beginnen? Alle versies en het concept worden verwijderd, de standaard-seizoensplanning en de werkwijze gaan terug naar die uit de plugin, en de leerlijn uit de plugin wordt opnieuw ingelezen en gepubliceerd. Dit kan niet ongedaan worden gemaakt. Typ RESET om door te gaan.', 'online-basketball-coach'));
			if (v === null) return;
			if (v.trim() !== 'RESET') { setErr(null); setNote(__('Niet opnieuw begonnen: je typte geen RESET.', 'online-basketball-coach')); return; }
			run(api('/leerlijn/beheer/opnieuw-beginnen', { method: 'POST', data: { sure: 'RESET' } }), __('Opnieuw begonnen. De leerlijn uit de plugin is ingelezen en gepubliceerd.', 'online-basketball-coach'));
		};
		const fromPlugin = () => window.confirm(sprintf(draft
			? __('De leerlijn uit de plugin (%s) als concept nemen? Het huidige concept (%s) wordt vervangen. Afbeeldingen en videolinks die je bij vaardigheden hebt gezet, gaan mee naar de vaardigheden die blijven. Je kunt het nieuwe concept daarna bekijken en publiceren.', 'online-basketball-coach')
			: __('De leerlijn uit de plugin (%s) als concept nemen? Afbeeldingen en videolinks die je zelf bij vaardigheden hebt gezet, blijven staan bij de vaardigheden die blijven. Je kunt het concept daarna bekijken en publiceren.', 'online-basketball-coach'), data.bundled.label, draft ? draft.label : ''))
			&& run(api('/leerlijn/beheer/uit-plugin', { method: 'POST', data: { replace: !!draft } }), __('De leerlijn uit de plugin staat in het concept. Bekijk de wijzigingen en publiceer als het goed is.', 'online-basketball-coach'));
		const usePrProposal = () => window.confirm(__('Het voorstel “spelprincipes met inhoud” in het concept zetten? Per vaardigheid komen de spelprincipes met hun rol (kern of ondersteunend) of Basis, per spelprincipe de teksten per leeftijd, de nieuwe vaardigheid Ruimte houden en de Dish-pass vanaf U16. De rest van de leerlijn blijft zoals hij is. Je kunt alles nalezen en aanpassen voor je publiceert.', 'online-basketball-coach'))
			&& (dirty && draft ? save() : Promise.resolve()).then(() => run(api('/leerlijn/beheer/spelprincipes-voorstel', { method: 'POST' }), __('Het voorstel staat in het concept. Loop het na onder Spelprincipes en publiceer als het goed is.', 'online-basketball-coach'))).catch(() => {});
		const useCorrections = () => window.confirm([
			__('De correcties in het concept zetten?', 'online-basketball-coach'),
			data.corrections.skills.length ? sprintf(__('Bij %s worden “Wat is het” en “Zo leer je het aan” vervangen door de verbeterde tekst.', 'online-basketball-coach'), data.corrections.skills.join(', ')) : '',
			data.corrections.goals ? sprintf(__('Bij %d leerdoelen komt “Waar let de trainer op?” erbij.', 'online-basketball-coach'), data.corrections.goals) : '',
			__('De rest van de leerlijn blijft zoals hij is. Je kunt alles nalezen en aanpassen voor je publiceert.', 'online-basketball-coach')].filter(Boolean).join(' '))
			&& (dirty && draft ? save() : Promise.resolve()).then(() => run(api('/leerlijn/beheer/correcties', { method: 'POST' }), __('De correcties staan in het concept. Lees ze na onder Vaardigheden en bij de leerdoelen (Waar let de trainer op?) en publiceer als het goed is.', 'online-basketball-coach'))).catch(() => {});
		const restore = (v) => window.confirm(sprintf(__('Versie %s terugzetten? Die wordt dan de leerlijn voor alle coaches.', 'online-basketball-coach'), v.label)) && run(api('/leerlijn/beheer/versies/' + v.id + '/terugzetten', { method: 'POST' }), sprintf(__('Versie %s is teruggezet.', 'online-basketball-coach'), v.label));

		// Proposals that ship with the plugin (data/leerlijn/voorstellen.json). Each one only while the leerlijn still has
		// what it was made for: the old name ("was"), the old phases ("from") or the old goal ("from_goal").
		const P = (data.suggest || {});
		const was = (x) => [].concat(x.was || []);
		const phStr = (ages) => LRN_AGES.map((a) => (ages || {})[a] || '-').join('');
		const phObj = (str) => Object.fromEntries(LRN_AGES.map((a, i) => [a, 'ATV'.indexOf(str[i]) >= 0 ? str[i] : null]));
		const lc = (v) => String(v || '').trim().toLowerCase();
		const tName = (c) => (d.themes.find((t) => t.code === c) || {}).name;
		const NG = P.new_goals || [];
		// The goal a proposal means: a new goal is found by its name (its code may differ), others by code.
		const goalOf = (dd, code) => { const ng = NG.find((x) => x.code === code); const g = ng ? dd.goals.find((y) => lc(y.name) === lc(ng.name)) : dd.goals.find((y) => y.code === code); return g ? g.code : null; };
		const goalComing = (dd, code) => !!goalOf(dd, code) || NG.some((x) => x.code === code && dd.themes.some((t) => t.name === x.theme));
		const pGoal = (g) => { const x = (P.goals || {})[g.code]; return x && (was(x).includes(g.name) || g.name === x.name) && ((x.name && g.name !== x.name) || (!g.desc && x.desc) || (x.theme && tName(g.theme) !== x.theme)) ? x : null; };
		const pTheme = (t) => { const x = (P.themes || {})[t.code]; return x && was(x).includes(t.name) && x.name !== t.name ? x : null; };
		const pNew = (P.new_themes || []).filter((x) => !d.themes.some((t) => t.name === x.name));
		const pNewGoals = NG.filter((x) => !d.goals.some((g) => lc(g.name) === lc(x.name)) && d.themes.some((t) => t.name === x.theme));
		const pSkill = (k) => {
			const x = (P.skills || {})[k.code];
			if (!x || !was(x).includes(k.name)) return null;
			const ph = x.ages && phStr(k.ages) === x.from && x.ages !== x.from;
			const mv = x.goal && k.goal === x.from_goal && goalComing(d, x.goal);
			return ph || mv ? x : null;
		};
		const pNewSkills = (P.new_skills || []).filter((x) => !d.skills.some((k) => lc(k.name) === lc(x.name)) && goalComing(d, x.goal));
		// Explanation for a skill ("what is it", "how to teach it"): by name, else by code; only into empty fields.
		const TX = P.skill_texts || {};
		const txByName = Object.fromEntries(Object.keys(TX).map((c) => [lc(TX[c].name), TX[c]]));
		const pSkillTxt = (k) => { const x = txByName[lc(k.name)] || TX[k.code]; return x && ((!k.desc && x.desc) || (!k.teach && x.teach)) ? x : null; };
		const sugg = draft ? d.goals.filter(pGoal).length + d.themes.filter(pTheme).length + pNew.length + pNewGoals.length + d.skills.filter(pSkill).length + pNewSkills.length + d.skills.filter(pSkillTxt).length : 0;
		const fillDesc = () => upd((n) => {
			const props = n.goals.map(pGoal);
			const skillProps = n.skills.map(pSkill);
			(P.new_themes || []).forEach((x) => {
				if (n.themes.some((t) => t.name === x.name)) return;
				const code = 'T' + lrnPad(lrnMax(n.themes.concat(pub.themes).map((t) => t.code), /^T(\d+)$/) + 1, 2);
				const i = n.themes.findIndex((t) => t.code === x.after);
				n.themes.splice(i < 0 ? n.themes.length : i + 1, 0, { code, name: x.name, sort: 0 });
			});
			n.themes.forEach((t) => { const x = pTheme(t); if (x) t.name = x.name; });
			n.goals.forEach((g, i) => {
				const x = props[i]; if (!x) return;
				if (x.name) g.name = x.name;
				if (!g.desc && x.desc) g.desc = x.desc;
				const t = x.theme && n.themes.find((y) => y.name === x.theme);
				if (t) g.theme = t.code;
			});
			NG.forEach((x) => {
				const t = n.themes.find((y) => y.name === x.theme);
				if (!t || n.goals.some((g) => lc(g.name) === lc(x.name))) return;
				const used = n.goals.concat(pub.goals).map((g) => g.code).concat(Object.keys(n.moves.goals || {}));
				const code = used.indexOf(x.code) < 0 ? x.code : 'L' + lrnPad(lrnMax(used, /^L(\d+)$/) + 1, 3);
				let at = -1; n.goals.forEach((g, i) => { if (g.theme === t.code) at = i; });
				n.goals.splice(at < 0 ? n.goals.length : at + 1, 0, { code, theme: t.code, name: x.name, desc: x.desc || '', ages: {} });
			});
			n.skills.forEach((k, i) => {
				const x = skillProps[i]; if (!x) return;
				if (x.ages && phStr(k.ages) === x.from) k.ages = phObj(x.ages);
				const g = x.goal && k.goal === x.from_goal && goalOf(n, x.goal);
				if (g) k.goal = g;
			});
			(P.new_skills || []).forEach((x) => {
				const goal = goalOf(n, x.goal);
				if (!goal || n.skills.some((k) => lc(k.name) === lc(x.name))) return;
				const p = x.code.slice(0, 3);
				const used = n.skills.concat(pub.skills).map((k) => k.code).concat(Object.keys(n.moves.skills || {}));
				const code = used.indexOf(x.code) < 0 ? x.code : p + '-' + lrnPad(lrnMax(used.filter((c) => c.indexOf(p + '-') === 0), /^[A-Z]{3}-(\d+)$/) + 1, 3);
				let at = -1; n.skills.forEach((k, i) => { if (k.goal === goal) at = i; });
				n.skills.splice(at < 0 ? n.skills.length : at + 1, 0, { code, cat: x.cat || '', name: x.name, goal, pr: x.pr || '', ages: phObj(x.ages) });
			});
			n.skills.forEach((k) => { const x = pSkillTxt(k); if (!x) return; if (!k.desc && x.desc) k.desc = x.desc; if (!k.teach && x.teach) k.teach = x.teach; });
			n.themes.forEach((t, i) => { t.sort = i + 1; });
		});
		const diff = draft ? lrnDiff(pub, d) : [];
		const changedGoals = new Set();
		const skillGoal = Object.fromEntries(d.skills.map((x) => [x.code, x.goal]));
		const pubSkillGoal = Object.fromEntries(pub.skills.map((x) => [x.code, x.goal]));
		diff.forEach((c) => {
			if (c.set === 'goals') changedGoals.add(c.code);
			if (c.set === 'skills') { if (skillGoal[c.code]) changedGoals.add(skillGoal[c.code]); if (pubSkillGoal[c.code]) changedGoals.add(pubSkillGoal[c.code]); }
		});
		const pubGoals = new Set(pub.goals.map((g) => g.code));
		const themes = d.themes;
		const curTheme = themes.find((t) => t.code === theme) || themes[0] || null;
		const goals = curTheme ? d.goals.filter((g) => g.theme === curTheme.code) : [];
		const curGoal = d.goals.find((g) => g.code === goal && (!curTheme || g.theme === curTheme.code)) || null;
		const themeName = (c) => (themes.find((t) => t.code === c) || {}).name || c;
		const goalName = (c) => (d.goals.find((g) => g.code === c) || pub.goals.find((g) => g.code === c) || {}).name || c;

		/* ----- themes ----- */
		const addTheme = () => {
			const code = 'T' + lrnPad(lrnMax(d.themes.concat(pub.themes).map((t) => t.code), /^T(\d+)$/) + 1, 2);
			upd((n) => { n.themes.push({ code, name: __('Nieuw thema', 'online-basketball-coach'), sort: n.themes.length + 1 }); });
			setTheme(code); setGoal(null);
		};
		const moveTheme = (i, by) => upd((n) => { const [t] = n.themes.splice(i, 1); n.themes.splice(i + by, 0, t); });
		const themeCol = h('section', { className: 'obc-lrn__pane obc-lrn__pane--themes' },
			h('h2', null, h('span', { className: 'obc-lrn__n' }, '1'), __('Thema’s', 'online-basketball-coach')),
			h('div', { className: 'obc-lrned__list' }, themes.map((t, i) => {
				const tg = d.goals.filter((g) => g.theme === t.code);
				const n = tg.length;
				const nAge = age ? tg.filter((g) => lrnGoalAges(d, g.code)[age]).length : 0;
				const on = curTheme && curTheme.code === t.code;
				return h('div', { key: t.code, className: cx('obc-lrned__theme', on && 'is-on') },
					h('button', { type: 'button', className: 'obc-lrned__pick', onClick: () => { setTheme(t.code); setGoal(null); setMerge(null); } },
						h('strong', null, t.name || __('(zonder naam)', 'online-basketball-coach')), h('span', null, age ? sprintf(__('%1$d van %2$d bij %3$s', 'online-basketball-coach'), nAge, n, age) : sprintf(n === 1 ? __('%d leerdoel', 'online-basketball-coach') : __('%d leerdoelen', 'online-basketball-coach'), n))),
					!ro && h('span', { className: 'obc-lrned__order' },
						h('button', { type: 'button', disabled: i === 0, onClick: () => moveTheme(i, -1), 'aria-label': __('Omhoog', 'online-basketball-coach') }, '▲'),
						h('button', { type: 'button', disabled: i === themes.length - 1, onClick: () => moveTheme(i, 1), 'aria-label': __('Omlaag', 'online-basketball-coach') }, '▼')));
			})),
			!ro && curTheme && h('div', { className: 'obc-lrned__box' },
				h(Field, { label: sprintf(__('Naam van thema %s', 'online-basketball-coach'), curTheme.code) },
					h('input', { className: 'obc-input', value: curTheme.name, maxLength: 80, onChange: (e) => { const v = e.target.value; upd((n) => { n.themes.find((t) => t.code === curTheme.code).name = v; }); } })),
				h(Btn, { size: 'sm', kind: 'ghost', disabled: goals.length > 0, title: goals.length ? __('Verplaats of verwijder eerst de leerdoelen van dit thema.', 'online-basketball-coach') : '', onClick: () => { upd((n) => { n.themes = n.themes.filter((t) => t.code !== curTheme.code); }); setTheme(null); } }, __('Thema verwijderen', 'online-basketball-coach'))),
			!ro && h(Btn, { kind: 'ghost', size: 'sm', onClick: addTheme }, '+ ' + __('Thema', 'online-basketball-coach')));

		/* ----- goals ----- */
		const addGoal = () => {
			const used = d.goals.concat(pub.goals).map((g) => g.code).concat(Object.keys((d.moves || {}).goals || {}));
			const code = 'L' + lrnPad(lrnMax(used, /^L(\d+)$/) + 1, 3);
			upd((n) => { n.goals.push({ code, theme: curTheme.code, name: '', ages: {} }); });
			setGoal(code); setMerge(null);
		};
		const goalCol = h('section', { className: 'obc-lrn__pane obc-lrn__pane--goals' },
			h('h2', null, h('span', { className: 'obc-lrn__n' }, '2'), curTheme ? sprintf(__('Leerdoelen · %s', 'online-basketball-coach'), curTheme.name) : __('Leerdoelen', 'online-basketball-coach')),
			goals.length ? h('div', { className: 'obc-lrned__goals' },
				h(LrnAgeHead, { ages: AG, extra: h('span', { className: 'obc-lrned__gname' }, '') }),
				goals.map((g) => {
					const ages = lrnGoalAges(d, g.code);
					const n = d.skills.filter((x) => x.goal === g.code).length;
					return h('button', { key: g.code, type: 'button', className: cx('obc-lrned__goal', curGoal && curGoal.code === g.code && 'is-on', age && !ages[age] && 'is-off'), onClick: () => { setGoal(g.code); setMerge(null); setDrop(null); } },
						h('span', { className: 'obc-lrned__gname' },
							h('strong', null, g.name || __('(nieuw leerdoel)', 'online-basketball-coach')),
							h('span', { className: 'obc-lrned__meta' }, g.code, ' · ', sprintf(n === 1 ? __('%d vaardigheid', 'online-basketball-coach') : __('%d vaardigheden', 'online-basketball-coach'), n),
								!pubGoals.has(g.code) ? h(Badge, { tone: 'accent' }, __('nieuw', 'online-basketball-coach')) : changedGoals.has(g.code) ? h(Badge, { tone: 'info' }, __('gewijzigd', 'online-basketball-coach')) : null)),
						AG.map((a) => h(LrnCell, { key: a, p: ages[a], wide: W })));
				})) : h('p', { className: 'obc-lrn__wait' }, curTheme ? __('Dit thema heeft nog geen leerdoelen.', 'online-basketball-coach') : __('Kies een thema.', 'online-basketball-coach')),
			!ro && curTheme && h(Btn, { kind: 'ghost', size: 'sm', onClick: addGoal }, '+ ' + __('Leerdoel', 'online-basketball-coach')),
			h('p', { className: 'obc-lrned__legend' }, ['A', 'T', 'V'].map((p) => h('span', { key: p }, lrnDot(p), ' ', LRN_PH[p])), h('span', null, h('span', { className: 'obc-lrned__cell is-empty' }, '–'), ' ', __('niet bij deze leeftijd', 'online-basketball-coach'))));

		/* ----- goal editor ----- */
		let editor;
		if (!curGoal) {
			editor = h('p', { className: 'obc-lrn__wait' }, ro ? __('Kies een leerdoel om de vaardigheden te zien.', 'online-basketball-coach') : __('Kies een leerdoel om het te bewerken.', 'online-basketball-coach'));
		} else {
			const g = curGoal;
			const ages = lrnGoalAges(d, g.code);
			const sk = d.skills.filter((x) => x.goal === g.code);
			const others = d.skills.filter((x) => x.goal !== g.code);
			const use = usage.goals[g.code] || null;
			const setG = (k, v) => upd((n) => { n.goals.find((x) => x.code === g.code)[k] = v; });
			const setS = (code, fn) => upd((n) => { fn(n.skills.find((x) => x.code === code)); });
			const prefix = () => {
				const count = {};
				const from = sk.length ? sk : d.skills.filter((x) => (d.goals.find((y) => y.code === x.goal) || {}).theme === g.theme);
				from.forEach((x) => { const p = x.code.slice(0, 3); count[p] = (count[p] || 0) + 1; });
				const best = Object.keys(count).sort((a, b) => count[b] - count[a])[0];
				if (best) return best;
				const t = String(themeName(g.theme)).normalize('NFD').replace(/[^A-Za-z]/g, '').toUpperCase();
				return (t + 'XXX').slice(0, 3);
			};
			const addSkill = () => {
				const p = prefix();
				const used = d.skills.concat(pub.skills).map((x) => x.code).concat(Object.keys((d.moves || {}).skills || {})).filter((c) => c.indexOf(p + '-') === 0);
				const code = p + '-' + lrnPad(lrnMax(used, /^[A-Z]{3}-(\d+)$/) + 1, 3);
				upd((n) => { n.skills.push({ code, cat: sk[0] ? sk[0].cat : themeName(g.theme), name: '', goal: g.code, pr: '', ages: {} }); });
			};
			const removeSkill = (code, to) => upd((n) => {
				n.skills = n.skills.filter((x) => x.code !== code);
				if (to) n.moves.skills[code] = to; else delete n.moves.skills[code];
				Object.keys(n.moves.skills).forEach((k) => { if (n.moves.skills[k] === code) { if (to) n.moves.skills[k] = to; else delete n.moves.skills[k]; } });
			});
			const doMerge = (to) => {
				upd((n) => {
					n.skills.forEach((x) => { if (x.goal === g.code) x.goal = to; });
					n.goals = n.goals.filter((x) => x.code !== g.code);
					if (to) n.moves.goals[g.code] = to;
					Object.keys(n.moves.goals).forEach((k) => { if (n.moves.goals[k] === g.code) { if (to) n.moves.goals[k] = to; else delete n.moves.goals[k]; } });
				});
				setGoal(to || null); setMerge(null);
				if (to) setTheme((d.goals.find((x) => x.code === to) || {}).theme || null);
			};
			const inUse = use && (use.exercises || use.trainings || use.plans);
			editor = h('section', { className: 'obc-lrn__pane obc-lrned__editor' },
				h('h2', null, h('span', { className: 'obc-lrn__n' }, '3'), ro ? __('Leerdoel', 'online-basketball-coach') : __('Leerdoel bewerken', 'online-basketball-coach'), h('span', { className: 'obc-lrned__code' }, g.code)),
				ro ? h(Fragment, null, h('p', { className: 'obc-lrn__goalname' }, g.name), g.desc && h('p', { className: 'obc-lrn__goaldesc' }, g.desc), g.look && h('p', { className: 'obc-lrn__goaldesc' }, h('strong', null, __('Waar let de trainer op?', 'online-basketball-coach') + ' '), g.look)) : h(Fragment, null,
					h(Field, { label: __('Naam', 'online-basketball-coach') }, h('input', { className: 'obc-input', value: g.name, maxLength: 160, placeholder: __('Bijv. Snel en langzaam dribbelen', 'online-basketball-coach'), onChange: (e) => setG('name', e.target.value) })),
					h(Field, { label: __('Beschrijving', 'online-basketball-coach') }, h('textarea', { className: 'obc-input', rows: 5, value: g.desc || '', maxLength: 600, placeholder: __('Wat de speler aan het eind kan en waar je als trainer op let. Trainers zien dit onder het leerdoel.', 'online-basketball-coach'), onChange: (e) => setG('desc', e.target.value) })),
					h(Field, { label: __('Waar let de trainer op?', 'online-basketball-coach'), hint: __('Gedrag dat je in een wedstrijd kunt zien, in één of twee zinnen. Bijv.: De speler stopt in balans en draait de bal weg van de verdediger.', 'online-basketball-coach') }, h('textarea', { className: 'obc-input', rows: 2, value: g.look || '', maxLength: 400, onChange: (e) => setG('look', e.target.value) })),
					h(Field, { label: __('Thema', 'online-basketball-coach') }, h('select', { className: 'obc-input', value: g.theme, onChange: (e) => { const v = e.target.value; setG('theme', v); setTheme(v); } }, themes.map((t) => h('option', { key: t.code, value: t.code }, t.name))))),
				h('div', { className: 'obc-lrned__derived' },
					h('div', { className: 'obc-lrned__row' }, h('span', { className: 'obc-lrned__rowlabel' }, __('Fase van het leerdoel', 'online-basketball-coach')), AG.map((a) => h(LrnCell, { key: a, p: ages[a], wide: W }))),
					h('p', { className: 'obc-muted obc-small' }, __('Volgt vanzelf uit de vaardigheden: per leeftijd de laagste fase van de vaardigheden eronder. Pas dus de fases van de vaardigheden aan. De seizoensplanning gebruikt deze fase; Leerlijnen toont alle fasen van de vaardigheden (bijv. A/V).', 'online-basketball-coach'))),
				// Leeraccent per age: empty = the sentence made from the skills (shown as placeholder).
				AG.some((a) => ages[a]) && h('div', { className: 'obc-lrned__accent' },
					h('h3', null, __('Leeraccent per leeftijd', 'online-basketball-coach')),
					h('p', { className: 'obc-muted obc-small' }, __('Trainers zien dit bovenaan het leerdoel in Leerlijnen. Leeg laten = de zin die vanzelf uit de vaardigheden volgt (grijs in het veld). Schrijf alleen iets als je het anders wilt zeggen.', 'online-basketball-coach')),
					AG.filter((a) => ages[a]).map((a) => {
						const auto = lrnAccent({ skills: d.skills }, Object.assign({}, g, { accent: {} }), a);
						const v = (g.accent || {})[a] || '';
						return ro ? h('p', { key: a, className: 'obc-lrn__goaldesc' }, h('strong', null, a + ': '), v || h('span', { className: 'obc-muted' }, auto))
							: h('label', { key: a, className: 'obc-lrned__accrow' }, h('span', { className: 'obc-lrned__agecol' }, a),
								h('textarea', { className: 'obc-input', rows: 1, value: v, maxLength: 300, placeholder: auto, 'aria-label': sprintf(__('Leeraccent %s', 'online-basketball-coach'), a), onChange: (e) => { const t = e.target.value; upd((n) => { const go = n.goals.find((x) => x.code === g.code); const acc = Object.assign({}, go.accent || {}); if (t.trim()) acc[a] = t; else delete acc[a]; if (Object.keys(acc).length) go.accent = acc; else delete go.accent; }); } }));
					})),
				h('div', { className: 'obc-lrned__skills' },
					h('div', { className: 'obc-lrned__row obc-lrned__row--head' }, h('span', { className: 'obc-lrned__rowlabel' }, age ? sprintf(__('Vaardigheden (%1$d, %2$d bij %3$s)', 'online-basketball-coach'), sk.length, sk.filter((x) => (x.ages || {})[age]).length, age) : sprintf(__('Vaardigheden (%d)', 'online-basketball-coach'), sk.length)), AG.map((a) => h('span', { key: a, className: 'obc-lrned__agecol' }, a)), !ro && h('span', { className: 'obc-lrned__x' })),
					sk.map((x) => {
						const n = usage.skills[x.code] || 0;
						return h(Fragment, { key: x.code },
							h('div', { className: cx('obc-lrned__row', age && !(x.ages || {})[age] && 'is-off') },
								h('span', { className: 'obc-lrned__rowlabel' },
									ro ? h('span', null, x.name) : h('input', { className: 'obc-input obc-input--sm', value: x.name, maxLength: 120, placeholder: __('Naam van de vaardigheid', 'online-basketball-coach'), 'aria-label': __('Naam van de vaardigheid', 'online-basketball-coach'), onChange: (e) => { const v = e.target.value; setS(x.code, (y) => { y.name = v; }); } }),
									h('span', { className: 'obc-lrned__meta' }, x.code, x.cat ? ' · ' + x.cat : '', n ? ' · ' + sprintf(n === 1 ? __('in %d oefening', 'online-basketball-coach') : __('in %d oefeningen', 'online-basketball-coach'), n) : '',
										' · ', h('button', { type: 'button', className: cx('obc-linkbtn', 'obc-lrned__txtbtn', !(x.desc || x.teach) && 'is-empty'), 'aria-expanded': txtOpen === x.code, onClick: () => setTxtOpen(txtOpen === x.code ? null : x.code) }, x.desc || x.teach ? __('Uitleg', 'online-basketball-coach') : __('Uitleg ontbreekt', 'online-basketball-coach')))),
								AG.map((a) => h(LrnCell, { key: a, p: (x.ages || {})[a], wide: W, label: x.name + ' ' + a, disabled: ro, onClick: () => setS(x.code, (y) => { y.ages = y.ages || {}; y.ages[a] = LRN_NEXT[y.ages[a] || ''] || null; }) })),
								!ro && h('button', { type: 'button', className: 'obc-lrned__x', 'aria-label': sprintf(__('%s weghalen', 'online-basketball-coach'), x.name), title: __('Weghalen bij dit leerdoel', 'online-basketball-coach'), onClick: () => (n ? setDrop({ skill: x.code, to: '' }) : removeSkill(x.code, '')) }, '×')),
							txtOpen === x.code && h('div', { className: 'obc-lrned__box obc-lrned__txt' }, ro
								? h(LrnSkillText, { skill: x, empty: true })
								: h(Fragment, null,
									h(Field, { label: __('Wat is het', 'online-basketball-coach') }, h('textarea', { className: 'obc-input', rows: 3, value: x.desc || '', maxLength: 600, placeholder: __('In 2 of 3 zinnen: wat de vaardigheid is en waarom je hem nodig hebt.', 'online-basketball-coach'), onChange: (e) => { const v = e.target.value; setS(x.code, (y) => { y.desc = v; }); } })),
									h(Field, { label: __('Zo leer je het aan', 'online-basketball-coach') }, h('textarea', { className: 'obc-input', rows: 6, value: x.teach || '', maxLength: 1200, placeholder: __('Aandachtspunten voor de trainer, één per regel.', 'online-basketball-coach'), onChange: (e) => { const v = e.target.value; setS(x.code, (y) => { y.teach = v; }); } })))),
							drop && drop.skill === x.code && h('div', { className: 'obc-lrned__box' },
								h('p', { className: 'obc-small' }, sprintf(__('“%1$s” zit in %2$d oefeningen van coaches. Kies de vaardigheid die er voortaan bij die oefeningen staat, of haal hem zonder vervanger weg.', 'online-basketball-coach'), x.name, n)),
								h('select', { className: 'obc-input obc-input--sm', value: drop.to, onChange: (e) => setDrop({ skill: x.code, to: e.target.value }) },
									h('option', { value: '' }, __('— geen vervanger —', 'online-basketball-coach')),
									d.goals.map((gg) => { const list = d.skills.filter((y) => y.goal === gg.code && y.code !== x.code); return list.length ? h('optgroup', { key: gg.code, label: gg.name }, list.map((y) => h('option', { key: y.code, value: y.code }, y.name))) : null; })),
								h('div', { className: 'obc-lrned__btns' },
									h(Btn, { size: 'sm', kind: 'danger', onClick: () => { removeSkill(x.code, drop.to); setDrop(null); } }, drop.to ? __('Samenvoegen', 'online-basketball-coach') : __('Weghalen', 'online-basketball-coach')),
									h(Btn, { size: 'sm', kind: 'ghost', onClick: () => setDrop(null) }, __('Annuleren', 'online-basketball-coach')))));
					}),
					!sk.length && h('p', { className: 'obc-muted obc-small' }, __('Nog geen vaardigheden. Zonder vaardigheden met een fase is het leerdoel bij geen enkele leeftijd te zien.', 'online-basketball-coach'))),
				!ro && h('div', { className: 'obc-lrned__btns' },
					h(Btn, { size: 'sm', kind: 'ghost', onClick: addSkill }, '+ ' + __('Nieuwe vaardigheid', 'online-basketball-coach')),
					others.length > 0 && h('select', { className: 'obc-input obc-input--sm', value: '', 'aria-label': __('Vaardigheid koppelen', 'online-basketball-coach'), onChange: (e) => { const v = e.target.value; if (v) setS(v, (y) => { y.goal = g.code; }); } },
						h('option', { value: '' }, '+ ' + __('Vaardigheid van een ander leerdoel hierheen halen…', 'online-basketball-coach')),
						d.goals.filter((gg) => gg.code !== g.code).map((gg) => { const list = others.filter((y) => y.goal === gg.code); return list.length ? h('optgroup', { key: gg.code, label: gg.name }, list.map((y) => h('option', { key: y.code, value: y.code }, y.name))) : null; }))),
				!ro && h('p', { className: 'obc-muted obc-small' }, __('Klik op een fase om die te wijzigen: – → A → T → V → –.', 'online-basketball-coach')),
				h('div', { className: 'obc-lrned__use' },
					h('strong', null, __('In gebruik', 'online-basketball-coach')),
					h('span', null, inUse
						? sprintf(__('Bij %1$d coaches: %2$d oefeningen, %3$d trainingen, %4$d keer in een seizoensplanning.', 'online-basketball-coach'), use.clubs, use.exercises, use.trainings, use.plans)
						: pubGoals.has(g.code) ? __('Nog niet gebruikt in oefeningen, trainingen of seizoensplanningen.', 'online-basketball-coach') : __('Nieuw leerdoel: nog nergens gebruikt.', 'online-basketball-coach'))),
				!ro && (merge
					? h('div', { className: 'obc-lrned__box' },
						h('p', { className: 'obc-small' }, inUse || sk.length
							? __('Kies het leerdoel waarmee je dit samenvoegt. De vaardigheden gaan mee, en bij het publiceren krijgen trainingen en seizoensplanningen van coaches het nieuwe leerdoel.', 'online-basketball-coach')
							: __('Dit leerdoel heeft geen vaardigheden en wordt nog niet gebruikt. Je kunt het verwijderen of samenvoegen.', 'online-basketball-coach')),
						h('select', { className: 'obc-input obc-input--sm', value: merge.to, onChange: (e) => setMerge({ to: e.target.value }) },
							h('option', { value: '' }, inUse || sk.length ? __('— kies een leerdoel —', 'online-basketball-coach') : __('— alleen verwijderen —', 'online-basketball-coach')),
							themes.map((t) => { const list = d.goals.filter((y) => y.theme === t.code && y.code !== g.code); return list.length ? h('optgroup', { key: t.code, label: t.name }, list.map((y) => h('option', { key: y.code, value: y.code }, y.name))) : null; })),
						h('div', { className: 'obc-lrned__btns' },
							h(Btn, { size: 'sm', kind: 'danger', disabled: !merge.to && !!(inUse || sk.length), onClick: () => doMerge(merge.to) }, merge.to ? __('Samenvoegen', 'online-basketball-coach') : __('Verwijderen', 'online-basketball-coach')),
							h(Btn, { size: 'sm', kind: 'ghost', onClick: () => setMerge(null) }, __('Annuleren', 'online-basketball-coach'))))
					: h(Btn, { size: 'sm', kind: 'ghost', onClick: () => setMerge({ to: '' }) }, __('Samenvoegen of verwijderen…', 'online-basketball-coach'))));
		}

		/* ----- changes ----- */
		const SET = { goals: __('Leerdoel', 'online-basketball-coach'), skills: __('Vaardigheid', 'online-basketball-coach'), principles: __('Spelprincipe', 'online-basketball-coach') };
		const say = (c) => {
			if (c.what === 'new') return __('nieuw', 'online-basketball-coach');
			if (c.what === 'gone') {
				const to = ((d.moves || {})[c.set] || {})[c.code];
				return to ? sprintf(__('samengevoegd met “%s”', 'online-basketball-coach'), c.set === 'goals' ? goalName(to) : ((d.skills.find((x) => x.code === to) || {}).name || to)) : __('verwijderd', 'online-basketball-coach');
			}
			if (c.what === 'name') return sprintf(__('naam was “%s”', 'online-basketball-coach'), c.old);
			if (c.what === 'desc') return c.set === 'skills' ? __('uitleg gewijzigd', 'online-basketball-coach') : __('beschrijving of waar de trainer op let gewijzigd', 'online-basketball-coach');
			if (c.what === 'links') return __('spelprincipes of rol gewijzigd', 'online-basketball-coach');
			if (c.what === 'texts') return __('teksten gewijzigd', 'online-basketball-coach');
			if (c.what === 'theme') return sprintf(__('ander thema: %1$s → %2$s', 'online-basketball-coach'), themeName(c.old), themeName(c.now));
			if (c.what === 'goal') return sprintf(__('ander leerdoel: %1$s → %2$s', 'online-basketball-coach'), goalName(c.old), goalName(c.now));
			return sprintf(__('%1$s: %2$s → %3$s', 'online-basketball-coach'), c.age, c.old ? LRN_PH[c.old] : '–', c.now ? LRN_PH[c.now] : '–');
		};
		const undo = (c) => {
			const key = c.set === 'principles' ? 'id' : 'code';
			const was = pub[c.set].find((x) => String(x[key]) === c.code);
			upd((n) => {
				const list = n[c.set];
				const cur = list.find((x) => String(x[key]) === c.code);
				if (c.what === 'new') n[c.set] = list.filter((x) => x !== cur);
				else if (c.what === 'gone') { list.push(clone(was)); delete (n.moves[c.set] || {})[c.code]; }
				else if (c.what === 'phase') { cur.ages = cur.ages || {}; cur.ages[c.age] = was.ages[c.age] || null; }
				else if (c.what === 'desc') { cur.desc = was.desc || ''; if (c.set === 'skills') cur.teach = was.teach || ''; if (c.set === 'goals') { if (was.look) cur.look = was.look; else delete cur.look; if (was.accent) cur.accent = Object.assign({}, was.accent); else delete cur.accent; } }
				else if (c.what === 'links') { cur.pr = was.pr || ''; cur.kern = was.kern || ''; if (was.basis) cur.basis = true; else delete cur.basis; }
				else if (c.what === 'texts') { cur.coach = was.coach || ''; ['alsdan', 'vraag', 'situatie'].forEach((f) => { if (was[f]) cur[f] = clone(was[f]); else delete cur[f]; }); }
				else cur[c.what] = was[c.what];
			});
		};
		const canUndo = (c) => {
			if (c.set === 'goals' && c.what === 'phase') return false;
			if (c.what === 'new' && c.set === 'goals') return !d.skills.some((x) => x.goal === c.code);
			if (c.what === 'gone' && c.set === 'goals') return d.themes.some((t) => t.code === (pub.goals.find((x) => x.code === c.code) || {}).theme);
			if (c.what === 'gone' && c.set === 'skills') return d.goals.some((g) => g.code === pubSkillGoal[c.code]);
			if (c.what === 'theme') return d.themes.some((t) => t.code === c.old);
			if (c.what === 'goal') return d.goals.some((g) => g.code === c.old);
			return true;
		};
		const changes = draft && h(Card, { title: sprintf(__('Wijzigingen in concept %s', 'online-basketball-coach'), d.label || ''), aside: h('span', { className: 'obc-muted obc-small' }, __('Ten opzichte van de gepubliceerde leerlijn', 'online-basketball-coach')) },
			diff.length ? h('ul', { className: 'obc-lrned__changes' }, diff.slice(0, 200).map((c, i) => h('li', { key: i },
				h(Badge, { tone: c.set === 'goals' ? 'info' : c.set === 'skills' ? 'neutral' : 'warn' }, SET[c.set]),
				h('span', { className: 'obc-lrned__cname' }, h('strong', null, c.name || c.code), ' ', h('span', { className: 'obc-muted' }, '— ', say(c))),
				c.set === 'goals' && c.what === 'phase' ? h('span', { className: 'obc-muted obc-small' }, __('volgt uit vaardigheden', 'online-basketball-coach')) : canUndo(c) && h(Btn, { size: 'sm', kind: 'ghost', onClick: () => undo(c) }, __('Ongedaan maken', 'online-basketball-coach'))))) : h(Empty, null, __('Nog geen wijzigingen ten opzichte van de gepubliceerde leerlijn.', 'online-basketball-coach')),
			diff.length > 200 && h('p', { className: 'obc-muted obc-small' }, sprintf(__('En nog %d wijzigingen.', 'online-basketball-coach'), diff.length - 200)));

		/* ----- one age at a time ----- */
		const ageBar = h('div', { className: 'obc-lrned__agebar' },
			h('div', { className: 'obc-seg', role: 'radiogroup', 'aria-label': __('Leeftijd', 'online-basketball-coach') },
				[''].concat(LRN_AGES).map((a) => h('button', { key: a || 'all', type: 'button', role: 'radio', 'aria-checked': age === a, className: cx('obc-seg__btn', age === a && 'is-active'), onClick: () => setAge(a) }, a || __('Alle leeftijden', 'online-basketball-coach')))),
			h('span', { className: 'obc-muted obc-small' }, age
				? (ro ? sprintf(__('Je ziet alleen de fase bij %s. Grijs: hoort niet bij %s.', 'online-basketball-coach'), age, age) : sprintf(__('Je ziet en wijzigt alleen de fase bij %1$s. Grijs: hoort (nog) niet bij %1$s; klik op de fase om het toe te voegen.', 'online-basketball-coach'), age))
				: __('Kies een leeftijd om de leerlijn voor één leeftijd na te lopen en aan te passen.', 'online-basketball-coach')));

		/* ----- other tabs ----- */
		const counts = (a) => ({ goals: d.goals.filter((g) => lrnGoalAges(d, g.code)[a]).length, skills: d.skills.filter((x) => (x.ages || {})[a]).length });
		const agesTab = h(Card, { title: __('Leeftijden', 'online-basketball-coach') },
			h('div', { className: 'obc-tablewrap' }, h('table', { className: 'obc-table' },
				h('thead', null, h('tr', null, h('th', null, __('Leeftijd', 'online-basketball-coach')), h('th', null, __('Jaren (circa)', 'online-basketball-coach')), h('th', null, __('Ontwikkelingsaccent', 'online-basketball-coach')), h('th', { className: 'is-num' }, __('Leerdoelen', 'online-basketball-coach')), h('th', { className: 'is-num' }, __('Vaardigheden', 'online-basketball-coach')))),
				h('tbody', null, LRN_AGES.map((a) => {
					const row = (d.ages || []).find((x) => x.code === a) || { code: a, years: '', accent: '' };
					const setA = (k, v) => upd((n) => { n.ages = n.ages || []; let r = n.ages.find((x) => x.code === a); if (!r) { r = { code: a, years: '', accent: '' }; n.ages.push(r); n.ages.sort((x, y) => LRN_AGES.indexOf(x.code) - LRN_AGES.indexOf(y.code)); } r[k] = v; });
					const c = counts(a);
					return h('tr', { key: a },
						h('td', null, h('strong', null, a)),
						h('td', null, ro ? row.years : h('input', { className: 'obc-input obc-input--sm', value: row.years, maxLength: 40, onChange: (e) => setA('years', e.target.value) })),
						h('td', null, ro ? row.accent : h('textarea', { className: 'obc-input', rows: 2, value: row.accent, maxLength: 400, onChange: (e) => setA('accent', e.target.value) })),
						h('td', { className: 'is-num' }, c.goals), h('td', { className: 'is-num' }, c.skills));
				})))));
		const addPrinciple = () => upd((n) => { const id = (n.principles || []).reduce((m, p) => Math.max(m, p.id), 0) + 1; n.principles.push({ id, moment: '', name: '', coach: '', ex: '', ages: {} }); });
		const setP = (id, fn) => upd((n) => { fn(n.principles.find((p) => p.id === id)); });
		// A skill's link with a game principle: role 'K' (kern), 'S' (supports) or null (no link).
		const setLink = (code, id, role) => upd((n) => {
			const y = n.skills.find((x) => x.code === code); if (!y) return;
			let pr = lrnIds(y.pr); let kern = lrnIds(y.kern).filter((k) => pr.indexOf(k) >= 0);
			if (role === null) { pr = pr.filter((k) => k !== id); kern = kern.filter((k) => k !== id); } else {
				if (pr.indexOf(id) < 0) pr.push(id);
				kern = role === 'K' ? (kern.indexOf(id) < 0 ? kern.concat(id) : kern) : kern.filter((k) => k !== id);
			}
			y.pr = pr.join(','); y.kern = kern.join(','); if (pr.length) delete y.basis;
		});
		const setBasis = (code, on) => upd((n) => { const y = n.skills.find((x) => x.code === code); if (!y) return; if (on) { y.basis = true; y.pr = ''; y.kern = ''; } else delete y.basis; });
		const goalNm = (c) => (d.goals.find((g) => g.code === c) || {}).name || c;
		const firstAge = (x) => LRN_AGES.find((a) => (x.ages || {})[a]);
		const ageSel = (val, onCh, label) => h('select', { className: 'obc-input obc-input--sm obc-lrned__agesel', value: val || '', 'aria-label': label, disabled: ro, onChange: (e) => onCh(e.target.value || null) }, h('option', { value: '' }, '—'), LRN_AGES.map((a) => h('option', { key: a, value: a }, a)));
		// Texts of a principle: "als … dan …" examples, coach questions and game situations, each for some ages or all.
		const textRows = (p, kind) => {
			const list = p[kind] || [];
			const setT = (fn) => setP(p.id, (x) => { x[kind] = clone(x[kind] || []); fn(x[kind]); if (!x[kind].length) delete x[kind]; });
			const field = (r, i, f, ph, rows) => ro ? h('span', null, r[f]) : h('textarea', { className: 'obc-input', rows, value: r[f] || '', maxLength: kind === 'alsdan' ? 300 : 600, placeholder: ph, 'aria-label': ph, onChange: (e) => { const v = e.target.value; setT((l) => { l[i][f] = v; }); } });
			return h('div', { className: 'obc-lrned__texts' },
				list.map((r, i) => h('div', { key: i, className: cx('obc-lrned__trow', kind === 'alsdan' && 'obc-lrned__trow--ad') },
					kind === 'alsdan' ? h(Fragment, null, field(r, i, 'als', __('Als …', 'online-basketball-coach'), 3), field(r, i, 'dan', __('dan …', 'online-basketball-coach'), 3)) : field(r, i, 'tekst', kind === 'vraag' ? __('Coachvraag', 'online-basketball-coach') : __('Spelsituatie', 'online-basketball-coach'), kind === 'vraag' ? 2 : 3),
					h('span', { className: 'obc-lrned__span' },
						h('span', { className: 'obc-muted obc-small' }, __('van', 'online-basketball-coach')), ageSel(r.van, (v) => setT((l) => { if (v) l[i].van = v; else delete l[i].van; }), __('Vanaf leeftijd', 'online-basketball-coach')),
						h('span', { className: 'obc-muted obc-small' }, __('t/m', 'online-basketball-coach')), ageSel(r.tot, (v) => setT((l) => { if (v) l[i].tot = v; else delete l[i].tot; }), __('Tot en met leeftijd', 'online-basketball-coach')),
						!ro && h('button', { type: 'button', className: 'obc-lrned__x', 'aria-label': __('Verwijderen', 'online-basketball-coach'), onClick: () => setT((l) => { l.splice(i, 1); }) }, '×')))),
				!list.length && h('p', { className: 'obc-muted obc-small', style: { margin: 0 } }, __('Nog niets.', 'online-basketball-coach')),
				!ro && h('button', { type: 'button', className: 'obc-linkbtn obc-small', style: { alignSelf: 'flex-start' }, onClick: () => setT((l) => { l.push(kind === 'alsdan' ? { als: '', dan: '' } : { tekst: '' }); }) }, '+ ' + (kind === 'alsdan' ? __('Voorbeeld', 'online-basketball-coach') : kind === 'vraag' ? __('Coachvraag', 'online-basketball-coach') : __('Spelsituatie', 'online-basketball-coach'))));
		};
		const prBox = (p) => {
			const linked = d.skills.filter((x) => lrnIds(x.pr).indexOf(p.id) >= 0).sort((a, b) => LRN_AGES.indexOf(firstAge(a)) - LRN_AGES.indexOf(firstAge(b)) || String(a.name).localeCompare(b.name));
			const isK = (x) => lrnIds(x.kern).indexOf(p.id) >= 0;
			const row = (x) => h('li', { key: x.code, className: cx('obc-lrned__plink', isK(x) && 'is-kern', age && !(x.ages || {})[age] && 'is-off') },
				h('span', { className: 'obc-lrned__plname' }, h('strong', null, x.name), h('span', { className: 'obc-muted obc-small' }, goalNm(x.goal) + (firstAge(x) ? ' · ' + sprintf(__('vanaf %s', 'online-basketball-coach'), firstAge(x)) : ''))),
				h('span', { className: 'obc-seg obc-seg--sm', role: 'radiogroup', 'aria-label': sprintf(__('Rol van %s', 'online-basketball-coach'), x.name) },
					[['K', __('Kern', 'online-basketball-coach')], ['S', __('Ondersteunend', 'online-basketball-coach')]].map(([r, l]) => h('button', { key: r, type: 'button', role: 'radio', disabled: ro, 'aria-checked': (r === 'K') === isK(x), className: cx('obc-seg__btn', (r === 'K') === isK(x) && 'is-active'), onClick: () => setLink(x.code, p.id, r) }, l))),
				!ro && h('button', { type: 'button', className: 'obc-lrned__x', 'aria-label': sprintf(__('%s loskoppelen', 'online-basketball-coach'), x.name), title: __('Loskoppelen', 'online-basketball-coach'), onClick: () => setLink(x.code, p.id, null) }, '×'));
			const kern = linked.filter(isK); const help = linked.filter((x) => !isK(x));
			return h('div', { className: 'obc-lrned__pbox' },
				h('div', { className: 'obc-lrned__pcol' },
					h('h4', null, sprintf(__('Kern (%d)', 'online-basketball-coach'), kern.length)), kern.length ? h('ul', null, kern.map(row)) : h('p', { className: 'obc-muted obc-small' }, __('Nog geen kernvaardigheid.', 'online-basketball-coach')),
					h('h4', null, sprintf(__('Ondersteunend (%d)', 'online-basketball-coach'), help.length)), help.length ? h('ul', null, help.map(row)) : h('p', { className: 'obc-muted obc-small' }, __('Geen.', 'online-basketball-coach')),
					!ro && h('select', { className: 'obc-input obc-input--sm', value: '', 'aria-label': __('Vaardigheid koppelen', 'online-basketball-coach'), onChange: (e) => { if (e.target.value) setLink(e.target.value, p.id, 'S'); } },
						h('option', { value: '' }, '+ ' + __('Vaardigheid koppelen…', 'online-basketball-coach')),
						d.goals.map((g) => { const l = d.skills.filter((x) => x.goal === g.code && lrnIds(x.pr).indexOf(p.id) < 0); return l.length ? h('optgroup', { key: g.code, label: g.name }, l.map((x) => h('option', { key: x.code, value: x.code }, x.name + (x.basis ? ' (basis)' : '')))) : null; }))),
				h('div', { className: 'obc-lrned__pcol' },
					h('h4', null, __('Als … dan …', 'online-basketball-coach')), textRows(p, 'alsdan'),
					h('h4', null, __('Coachvraag', 'online-basketball-coach')), textRows(p, 'vraag'),
					h('h4', null, __('Spelsituatie', 'online-basketball-coach')), textRows(p, 'situatie'),
					h('p', { className: 'obc-muted obc-small', style: { margin: 0 } }, __('Zonder leeftijden geldt een tekst voor elke leeftijd waarbij het spelprincipe speelt. Trainers zien bij een leeftijd alleen de teksten die daarbij horen.', 'online-basketball-coach'))));
		};
		const unsorted = d.skills.filter((x) => !lrnIds(x.pr).length && !x.basis);
		const basisList = d.skills.filter((x) => x.basis && !lrnIds(x.pr).length);
		const sortCard = h(Card, { title: sprintf(__('Nog niet ingedeeld (%d)', 'online-basketball-coach'), unsorted.length), aside: h('span', { className: 'obc-muted obc-small' }, __('Vaardigheden zonder spelprincipe die ook geen Basis zijn', 'online-basketball-coach')) },
			unsorted.length ? h('ul', { className: 'obc-lrned__unsorted' }, unsorted.map((x) => h('li', { key: x.code },
				h('span', { className: 'obc-lrned__plname' }, h('strong', null, x.name), h('span', { className: 'obc-muted obc-small' }, goalNm(x.goal))),
				!ro && h('select', { className: 'obc-input obc-input--sm', value: '', 'aria-label': sprintf(__('%s koppelen aan een spelprincipe', 'online-basketball-coach'), x.name), onChange: (e) => { if (e.target.value) setLink(x.code, parseInt(e.target.value, 10), 'K'); } },
					h('option', { value: '' }, __('Kern van…', 'online-basketball-coach')), (d.principles || []).map((p) => h('option', { key: p.id, value: p.id }, p.id + '. ' + p.name))),
				!ro && h(Btn, { size: 'sm', kind: 'ghost', onClick: () => setBasis(x.code, true) }, __('Basis', 'online-basketball-coach'))))) : h('p', { className: 'obc-muted obc-small', style: { margin: 0 } }, __('Elke vaardigheid hoort bij een spelprincipe of is Basis.', 'online-basketball-coach')),
			basisList.length > 0 && h('details', { className: 'obc-lrned__basis' },
				h('summary', null, sprintf(__('Basis: %d vaardigheden, bewust zonder spelprincipe', 'online-basketball-coach'), basisList.length)),
				h('ul', { className: 'obc-lrned__unsorted' }, basisList.map((x) => h('li', { key: x.code },
					h('span', { className: 'obc-lrned__plname' }, h('strong', null, x.name), h('span', { className: 'obc-muted obc-small' }, goalNm(x.goal))),
					!ro && h(Btn, { size: 'sm', kind: 'ghost', onClick: () => setBasis(x.code, false) }, __('Geen basis', 'online-basketball-coach')))))));
		const principlesTab = h(Fragment, null, h(Card, { title: __('Spelprincipes', 'online-basketball-coach'), aside: !ro && h(Btn, { size: 'sm', kind: 'ghost', onClick: addPrinciple }, '+ ' + __('Spelprincipe', 'online-basketball-coach')) },
			h('div', { className: 'obc-lrned__principles' },
				h(LrnAgeHead, { ages: AG, extra: h('span', { className: 'obc-lrned__pname' }, '') }),
				(d.principles || []).map((p) => {
					const linked = d.skills.filter((x) => lrnIds(x.pr).indexOf(p.id) >= 0);
					const nk = linked.filter((x) => lrnIds(x.kern).indexOf(p.id) >= 0).length;
					const nt = (p.alsdan || []).length + (p.vraag || []).length + (p.situatie || []).length;
					return h(Fragment, { key: p.id }, h('div', { className: cx('obc-lrned__principle', age && !(p.ages || {})[age] && 'is-off') },
					h('div', { className: 'obc-lrned__pname' },
						ro ? h(Fragment, null, h('strong', null, p.id + '. ' + p.name), h('span', { className: 'obc-muted obc-small' }, [p.en, p.moment, p.coach].filter(Boolean).join(' · ')))
							: h(Fragment, null,
								h('div', { className: 'obc-lrned__btns' }, h('span', { className: 'obc-lrned__code' }, p.id),
									h('input', { className: 'obc-input obc-input--sm', style: { flex: 1 }, value: p.name, placeholder: __('Spelprincipe', 'online-basketball-coach'), 'aria-label': __('Spelprincipe', 'online-basketball-coach'), onChange: (e) => { const v = e.target.value; setP(p.id, (x) => { x.name = v; }); } }),
									h('input', { className: 'obc-input obc-input--sm', style: { width: '130px' }, value: p.moment, placeholder: __('Spelmoment', 'online-basketball-coach'), 'aria-label': __('Spelmoment', 'online-basketball-coach'), onChange: (e) => { const v = e.target.value; setP(p.id, (x) => { x.moment = v; }); } })),
								h('input', { className: 'obc-input obc-input--sm', value: p.en || '', placeholder: __('Naam in het Masterplan', 'online-basketball-coach'), 'aria-label': __('Naam in het Masterplan', 'online-basketball-coach'), onChange: (e) => { const v = e.target.value; setP(p.id, (x) => { x.en = v; }); } }),
								h('input', { className: 'obc-input obc-input--sm', value: p.coach, placeholder: __('Eenvoudige coachtaal', 'online-basketball-coach'), 'aria-label': __('Eenvoudige coachtaal', 'online-basketball-coach'), onChange: (e) => { const v = e.target.value; setP(p.id, (x) => { x.coach = v; }); } }),
								h('input', { className: 'obc-input obc-input--sm', value: p.ex, placeholder: __('Voorbeelden', 'online-basketball-coach'), 'aria-label': __('Voorbeelden', 'online-basketball-coach'), onChange: (e) => { const v = e.target.value; setP(p.id, (x) => { x.ex = v; }); } })),
						h('button', { type: 'button', className: 'obc-linkbtn obc-small', style: { alignSelf: 'flex-start' }, 'aria-expanded': pOpen === p.id, onClick: () => setPOpen(pOpen === p.id ? null : p.id) },
							sprintf(__('Vaardigheden en teksten: %1$d kern · %2$d helpt · %3$d teksten', 'online-basketball-coach'), nk, linked.length - nk, nt) + (pOpen === p.id ? ' ▴' : ' ▾'))),
					AG.map((a) => h(LrnCell, { key: a, p: (p.ages || {})[a], wide: W, disabled: ro, label: (p.name || '') + ' ' + a, onClick: () => setP(p.id, (x) => { x.ages = x.ages || {}; x.ages[a] = LRN_NEXT[x.ages[a] || ''] || null; }) })),
					!ro && h('button', { type: 'button', className: 'obc-lrned__x', 'aria-label': __('Verwijderen', 'online-basketball-coach'), onClick: () => window.confirm(sprintf(__('Spelprincipe “%s” verwijderen?', 'online-basketball-coach'), p.name)) && upd((n) => { n.principles = n.principles.filter((x) => x.id !== p.id); }) }, '×')),
					pOpen === p.id && prBox(p));
				}))), sortCard);
		const ST = { published: [__('Gepubliceerd', 'online-basketball-coach'), 'accent'], draft: [__('Concept', 'online-basketball-coach'), 'warn'], archived: [__('Eerder gepubliceerd', 'online-basketball-coach'), 'neutral'] };
		const download = () => run(api('/leerlijn/beheer/export').then((r) => {
			const slug = String(r.label || 'leerlijn').toLowerCase().normalize('NFD').replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '');
			const url = URL.createObjectURL(new Blob([JSON.stringify(r, null, 1)], { type: 'application/json' }));
			const a = document.createElement('a');
			a.href = url; a.download = 'leerlijn-' + slug + '.json'; document.body.appendChild(a); a.click(); a.remove();
			setTimeout(() => URL.revokeObjectURL(url), 4000);
			return data;
		}), __('De gepubliceerde leerlijn is gedownload.', 'online-basketball-coach'));
		const versionsTab = h(Card, { title: __('Versies', 'online-basketball-coach'), aside: data.published && h(Btn, { size: 'sm', kind: 'ghost', disabled: busy, onClick: download }, __('Gepubliceerde leerlijn downloaden', 'online-basketball-coach')) },
			h('p', { className: 'obc-muted obc-small', style: { marginTop: 0 } }, __('Downloaden geeft een bestand met de gepubliceerde leerlijn, met wat er is samengevoegd. Daarmee kan deze leerlijn de standaard in de plugin worden.', 'online-basketball-coach')),
			h('div', { className: 'obc-tablewrap' }, h('table', { className: 'obc-table' },
				h('thead', null, h('tr', null, h('th', null, __('Versie', 'online-basketball-coach')), h('th', null, __('Status', 'online-basketball-coach')), h('th', null, __('Gemaakt', 'online-basketball-coach')), h('th', null, __('Gepubliceerd', 'online-basketball-coach')), h('th', null, __('Bron', 'online-basketball-coach')), h('th', null, ''))),
				h('tbody', null, data.versions.map((v) => h('tr', { key: v.id },
					h('td', null, h('strong', null, v.label)),
					h('td', null, h(Badge, { tone: (ST[v.status] || [])[1] }, (ST[v.status] || [v.status])[0])),
					h('td', null, fmtDateTime(v.created_at)),
					h('td', null, v.published_at ? fmtDateTime(v.published_at) : '—'),
					h('td', null, v.filename && v.filename !== 'app' ? v.filename : __('Bewerkt in de app', 'online-basketball-coach')),
					h('td', null, v.status === 'archived' && h(Btn, { size: 'sm', kind: 'ghost', disabled: busy, onClick: () => restore(v) }, __('Terugzetten', 'online-basketball-coach')))))))),
			data.bundled && !data.bundled.same && !(draft && draft.filename === data.bundled.file && draft.label === data.bundled.label) && h('div', { className: 'obc-lrned__plugin' },
				h('div', null,
					h('strong', null, sprintf(__('Leerlijn uit de plugin: %s', 'online-basketball-coach'), data.bundled.label)),
					h('p', { className: 'obc-muted obc-small' }, sprintf(__('%1$d thema’s · %2$d leerdoelen · %3$d vaardigheden. De plugin heeft een andere leerlijn dan deze site. Neem hem als concept: je ziet wat er verandert en publiceert zelf. Codes die zijn samengevoegd, gaan bij publiceren mee in oefeningen, trainingen en planningen.', 'online-basketball-coach'), data.bundled.counts.themes, data.bundled.counts.goals, data.bundled.counts.skills)),
					draft && h('p', { className: 'obc-muted obc-small' }, __('Er is al een concept. Dat wordt vervangen door de leerlijn uit de plugin; afbeeldingen en videolinks uit het concept gaan mee naar de vaardigheden die blijven.', 'online-basketball-coach'))),
				h(Btn, { disabled: busy, onClick: fromPlugin }, __('Als concept nemen…', 'online-basketball-coach'))),
			data.fresh && h('div', { className: 'obc-lrned__fresh' },
				h('div', null,
					h('strong', null, __('Opnieuw beginnen', 'online-basketball-coach')),
					h('p', { className: 'obc-muted obc-small' }, __('Alleen op de demosite. Verwijdert alle versies en het concept, zet de standaard-seizoensplanning en de werkwijze terug naar die uit de plugin en leest de leerlijn uit de plugin opnieuw in, alsof de plugin net is geïnstalleerd. Oefeningen, planningen en trainingen van verenigingen blijven staan.', 'online-basketball-coach'))),
				h(Btn, { kind: 'danger', disabled: busy, onClick: fresh }, __('Opnieuw beginnen…', 'online-basketball-coach'))));

		/* ----- page ----- */
		const report = draft ? draft.report || {} : {};
		const pc = data.published ? data.published.counts : null;
		const bar = h('div', { className: 'obc-lrned__bar' },
			h('div', { className: 'obc-lrned__ver' },
				h('span', { className: 'obc-lrned__verlabel' }, __('Gepubliceerd', 'online-basketball-coach')),
				data.published ? h(Fragment, null, h('strong', null, data.published.label), h('span', { className: 'obc-muted obc-small' }, sprintf(__('%1$d thema’s · %2$d leerdoelen · %3$d vaardigheden · sinds %4$s', 'online-basketball-coach'), pc.themes, pc.goals, pc.skills, fmtDate(data.published.published_at)))) : h('span', { className: 'obc-muted' }, __('Nog geen leerlijn gepubliceerd', 'online-basketball-coach'))),
			draft ? h('div', { className: 'obc-lrned__ver obc-lrned__ver--draft' },
				h('span', { className: 'obc-lrned__verlabel' }, __('Concept', 'online-basketball-coach')),
				h('input', { className: 'obc-input obc-input--sm obc-lrned__label', value: d.label || '', maxLength: 120, 'aria-label': __('Naam van de versie', 'online-basketball-coach'), onChange: (e) => { const v = e.target.value; upd((n) => { n.label = v; }); } }),
				h(Badge, { tone: diff.length ? 'info' : 'neutral' }, sprintf(diff.length === 1 ? __('%d wijziging', 'online-basketball-coach') : __('%d wijzigingen', 'online-basketball-coach'), diff.length)),
				dirty && h(Badge, { tone: 'warn' }, __('niet opgeslagen', 'online-basketball-coach')),
				h('span', { className: 'obc-lrned__actions' },
					dirty && h(Btn, { kind: 'ghost', size: 'sm', disabled: busy, onClick: save }, __('Opslaan in concept', 'online-basketball-coach')),
					h(Btn, { kind: 'ghost', size: 'sm', disabled: busy, onClick: discard }, __('Concept weggooien', 'online-basketball-coach'))))
				: h('div', { className: 'obc-lrned__ver obc-lrned__ver--draft' },
					h('span', { className: 'obc-muted obc-small' }, __('Je bekijkt de gepubliceerde leerlijn. Om te bewerken maak je eerst een concept met Concept maken.', 'online-basketball-coach'))));
		// A skill edited on the Vaardigheden tab is saved in the draft on the server: the working copy follows.
		const onRaw = (raw) => setD((prev) => { const n = clone(prev); const k = (n.skills || []).find((x) => x.code === raw.code); if (k) { ['desc', 'teach'].forEach((f) => { if (raw[f]) k[f] = raw[f]; else delete k[f]; }); if (raw.media && raw.media.length) k.media = raw.media; else delete k.media; if (raw.ages) k.ages = raw.ages; } return n; });
		// The Vaardigheden and Seizoensplanning tabs save into the concept on the server: unsaved changes go first.
		const toTab = (k) => { if (dirty && draft && (k === 'vaardigheden' || k === 'seizoen' || k === 'voordrachten' || k === 'oefeningen')) save().then(() => setTab(k), () => {}); else setTab(k); };
		const tabs = [['doelen', __('Thema’s en leerdoelen', 'online-basketball-coach')], ['vaardigheden', __('Vaardigheden', 'online-basketball-coach')], ['leeftijden', __('Leeftijden', 'online-basketball-coach')], ['principes', __('Spelprincipes', 'online-basketball-coach')], ['coachkaart', __('Coachkaart', 'online-basketball-coach')], ['versies', __('Versies', 'online-basketball-coach')]];
		return h(Page, {
			title: __('Leerlijn beheren', 'online-basketball-coach'), eyebrow: __('Redactie', 'online-basketball-coach') + ' · ' + (draft ? __('Concept in bewerking', 'online-basketball-coach') : __('Gepubliceerde versie', 'online-basketball-coach')),
			actions: draft
				? h(Btn, { kind: 'primary', disabled: busy || (!dirty && (report.errors || []).length > 0), onClick: publish }, __('Publiceren…', 'online-basketball-coach'))
				: h(Btn, { kind: 'primary', disabled: busy || !data.published, onClick: start }, __('Concept maken', 'online-basketball-coach')),
		},
		h('div', { className: 'obc-lrn obc-lrned' },
			h('p', { className: 'obc-muted', style: { margin: 0 } }, __('Eén leerlijn voor alle coaches. Je werkt in een concept; coaches zien je wijzigingen pas als je het concept publiceert. Een eerdere versie kun je altijd terugzetten.', 'online-basketball-coach')),
			bar,
			err && h(ErrorNote, { error: err }),
			note && h(Alert, { tone: 'ok', onClose: () => setNote(null) }, note),
			sugg > 0 && h(Alert, { tone: 'info' }, h('div', { className: 'obc-lrned__btns' },
				h('span', { style: { flex: 1 } }, sprintf(sugg === 1 ? __('Er staat %d voorstel klaar voor de leerlijn.', 'online-basketball-coach') : __('Er staan %d voorstellen klaar voor de leerlijn: nieuwe namen en beschrijvingen, nieuwe leerdoelen en vaardigheden, en leeftijden volgens het Masterplan.', 'online-basketball-coach'), sugg) + ' ' + __('Vul ze in, lees ze na en pas ze aan waar nodig. Coaches zien ze pas na publiceren.', 'online-basketball-coach')),
				h(Btn, { size: 'sm', kind: 'primary', onClick: fillDesc }, __('Voorstellen invullen', 'online-basketball-coach')))),
			data.pr_proposal && h(Alert, { tone: 'info' }, h('div', { className: 'obc-lrned__btns' },
				h('span', { style: { flex: 1 } }, __('Het voorstel “spelprincipes met inhoud” staat klaar: per vaardigheid de rol bij elk spelprincipe (kern of ondersteunend) of Basis, per spelprincipe Als-Dan-voorbeelden, coachvragen en spelsituaties per leeftijd, de nieuwe vaardigheid Ruimte houden en de Dish-pass vanaf U16.', 'online-basketball-coach')),
				h(Btn, { size: 'sm', kind: 'primary', disabled: busy, onClick: usePrProposal }, __('In het concept zetten…', 'online-basketball-coach')))),
			data.corrections && h(Alert, { tone: 'info' }, h('div', { className: 'obc-lrned__btns' },
				h('span', { style: { flex: 1 } }, h('strong', null, data.corrections.label + '. '), [data.corrections.skills.length ? sprintf(__('Verbeterde uitleg voor %s.', 'online-basketball-coach'), data.corrections.skills.join(', ')) : '', data.corrections.goals ? sprintf(__('Bij %d leerdoelen: waar let de trainer op in de wedstrijd.', 'online-basketball-coach'), data.corrections.goals) : ''].filter(Boolean).join(' ')),
				h(Btn, { size: 'sm', kind: 'primary', disabled: busy, onClick: useCorrections }, __('In het concept zetten…', 'online-basketball-coach')))),
			draft && (report.errors || []).length > 0 && !dirty && h(Alert, { tone: 'error' }, h('strong', null, __('Dit moet nog worden opgelost voor je kunt publiceren:', 'online-basketball-coach')), h('ul', null, report.errors.map((e, i) => h('li', { key: i }, e)))),
			draft && (report.warnings || []).length > 0 && !dirty && h(Alert, { tone: 'warn' }, h('ul', { style: { margin: 0 } }, report.warnings.map((e, i) => h('li', { key: i }, e)))),
			h(Tabs, { tabs, value: tab, onChange: toTab }),
			(tab === 'doelen' || tab === 'principes') && ageBar,
			tab === 'doelen' && h('div', { className: 'obc-lrned__panes', style: gridVars }, themeCol, goalCol, editor),
			tab === 'leeftijden' && agesTab,
			tab === 'principes' && h('div', { style: gridVars }, principlesTab),
			tab === 'versies' && versionsTab,
			tab === 'coachkaart' && h(LrnCoachTab),
			tab === 'vaardigheden' && h(LrnSkillsTab, { onRaw, ro: !draft, ver: draft ? 'd' + draft.id : 'p', open: openSkill }),
			tab !== 'versies' && tab !== 'seizoen' && tab !== 'voordrachten' && tab !== 'oefeningen' && changes));
	}

	/* ---------------- technical training plan ---------------- */

	/** Menu: [route, label, visible]. */
	function menuGroups(club, can) {
		if (club.kind === 'central') {
			return [[__('Voor alle coaches', 'online-basketball-coach'), [['oefeningen', __('Oefeningen', 'online-basketball-coach'), true], ['videos', __('Video’s', 'online-basketball-coach'), true], ['wiki', __('Wiki', 'online-basketball-coach'), true], ['vaardigheden', __('Vaardigheden', 'online-basketball-coach'), true], ['leerlijnbeheer', __('Leerlijn beheren', 'online-basketball-coach'), !!CFG.lrnAdmin], ['beheer', __('Instellingen', 'online-basketball-coach'), true], ['help', __('Help', 'online-basketball-coach'), true]]]];
		}
		return [
			[null, [['dashboard', __('Dashboard', 'online-basketball-coach'), true]]],
			[__('Coachen', 'online-basketball-coach'), [
				['opleidingsplan', __('Opleidingsplan', 'online-basketball-coach'), true],
				['leerlijn', __('Leerlijn', 'online-basketball-coach'), !!CFG.leerlijn],
				['planbord', __('Planbord', 'online-basketball-coach'), !!club.season_plan],
				// With the leerlijn, coaches work with themes and goals; the skill library stays behind the scenes.
				['vaardigheden', __('Vaardigheden', 'online-basketball-coach'), !CFG.leerlijn],
				['oefeningen', __('Oefeningen', 'online-basketball-coach'), true],
				['videos', __('Video’s', 'online-basketball-coach'), true],
				['trainingen', __('Trainingen', 'online-basketball-coach'), true],
				['playbook', __('Playbooks', 'online-basketball-coach'), true],
				['wiki', __('Wiki', 'online-basketball-coach'), true],
			]],
			[__('Mijn omgeving', 'online-basketball-coach'), [
				['teams', __('Teams', 'online-basketball-coach'), can('team.read')],
				['beheer', __('Instellingen', 'online-basketball-coach'), can('club.settings')],
				['help', __('Help', 'online-basketball-coach'), true],
			]],
		];
	}

	const IconBall = (size) => h('svg', { width: size || 32, height: size || 32, viewBox: '0 0 32 32', 'aria-hidden': true },
		h('circle', { cx: 16, cy: 16, r: 14.5, fill: 'var(--obc-accent)' }),
		h('path', { d: 'M16 1.5v29M1.5 16h29M5.6 5.8c5.4 4.6 5.4 15.8 0 20.4M26.4 5.8c-5.4 4.6-5.4 15.8 0 20.4', fill: 'none', stroke: '#1b1b1b', strokeWidth: 1.4, strokeLinecap: 'round' }));

	/* ---------- onboarding: no workspace yet ---------- */

	const TC_PORTAAL = 'https://tcportaal.nl';

	function Onboarding({ me, onDone }) {
		const [f, bind] = useForm({ name: me.user.name || '', kind: 'personal' });
		const [submit, busy, error] = useSubmit(() => api('/clubs', { method: 'POST', data: f }), onDone);
		const club = CFG.tcPortaal && h('p', { className: 'obc-hint' }, __('Coach je bij een vereniging? Clubcoaches werken met het opleidingsplan van hun vereniging in TC Portaal.', 'online-basketball-coach'), ' ', h('a', { href: TC_PORTAAL, target: '_blank', rel: 'noopener' }, __('Naar tcportaal.nl →', 'online-basketball-coach')));
		if (!me.can_create) {
			return h('div', { className: 'obc-standalone' }, h(Card, { title: __('Nog geen toegang', 'online-basketball-coach') }, h('p', null, __('Je hebt nog geen coachomgeving en zelf aanmelden staat uit. Neem contact op met de beheerder van deze site.', 'online-basketball-coach')), club));
		}
		return h('div', { className: 'obc-onboard' },
			h('div', { className: 'obc-onboard__hero' },
				IconBall(56),
				h('h1', { className: 'obc-title' }, __('Welkom bij Online Basketball Coach', 'online-basketball-coach')),
				h('p', { className: 'obc-lead' }, __('Jouw eigen plek als zelfstandige coach: opleidingsplan, vaardigheden, oefeningen, trainingen en playbooks voor de teams die jij traint.', 'online-basketball-coach'))),
			h(Card, { title: __('Je coachomgeving aanmaken', 'online-basketball-coach') },
				h(FormGrid, { onSubmit: submit, busy, error, submitLabel: busy ? __('Bezig…', 'online-basketball-coach') : __('Aan de slag', 'online-basketball-coach') },
					h(Field, { label: __('Naam', 'online-basketball-coach'), wide: true }, h('input', Object.assign({ className: 'obc-input', required: true, maxLength: 190, placeholder: __('Bijv. Coach Sanne', 'online-basketball-coach') }, bind('name'))))),
				h('p', { className: 'obc-hint', style: { marginTop: 12 } }, CFG.nbb ? __('We zetten de NBB-leeftijdscategorieën (U10 t/m senioren), de vaardigheidscategorieën en het huidige seizoen alvast klaar. Daarna richt je in een paar stappen je opleidingsplan en vaardighedenbibliotheek in.', 'online-basketball-coach') : __('We zetten de leeftijdscategorieën (U10 t/m senioren), de vaardigheidscategorieën en het huidige seizoen alvast klaar. Daarna richt je in een paar stappen je opleidingsplan en vaardighedenbibliotheek in.', 'online-basketball-coach'))),
			club);
	}

	/* ---------- setup wizard: after the workspace is made (and later via #/start) ---------- */

	const WIZ_STEPS = [['omgeving', __('Omgeving', 'online-basketball-coach')], ['plan', __('Opleidingsplan', 'online-basketball-coach')], ['planbord', __('Planbord', 'online-basketball-coach')], ['klaar', __('Klaar', 'online-basketball-coach')]];

	/** One choice in the wizard: a card with a radio button. */
	function WizChoice({ name, value, checked, onChange, title, text, children }) {
		return h('label', { style: { display: 'flex', gap: '12px', alignItems: 'flex-start', padding: '14px 16px', border: '1px solid ' + (checked ? 'var(--obc-accent)' : 'var(--obc-line)'), borderRadius: '10px', background: checked ? 'var(--obc-paper)' : '#fff', cursor: 'pointer' } },
			h('input', { type: 'radio', name, value, checked, onChange: () => onChange(value), style: { marginTop: '4px', width: '18px', height: '18px', flex: 'none' } }),
			h('span', { style: { display: 'flex', flexDirection: 'column', gap: '4px', minWidth: 0 } }, h('strong', null, title), text && h('span', { className: 'obc-small obc-muted' }, text), children));
	}

	/**
	 * Setup wizard, one step after the other: what the workspace already has, the development plan (basic plan, the
	 * Masterplan where the NBB applies, or later), the planning board (basic planning for every empty age group), done.
	 */
	function SetupWizard({ ctx }) {
		const [step, setStep] = useState('omgeving');
		const [notes, setNotes] = useState([]);
		const [choice, setChoice] = useState(null);
		const [showMp, setShowMp] = useState(false);
		const [busy, setBusy] = useState(false);
		const [err, setErr] = useState(null);
		const [ds, reloadDash] = useLoad(() => api(ctx.base + '/dashboard'), [ctx.clubId]);
		const [ps, reloadPlan] = useLoad(() => api(ctx.base + '/plan'), [ctx.clubId]);
		const season = ds.data && ds.data.season;
		const [bs, reloadBasis] = useLoad(() => (step === 'planbord' && season ? api(ctx.base + '/season-plan/basis?season_id=' + season.id) : Promise.resolve(null)), [ctx.clubId, step, season && season.id]);
		const at = WIZ_STEPS.findIndex((x) => x[0] === step);
		const note = (t) => t && setNotes((n) => n.concat([t]));
		const goStep = (k) => { setErr(null); setStep(k); window.scrollTo(0, 0); };
		const stepper = h('ol', { className: 'obc-steps', style: { listStyle: 'none', margin: 0, padding: 0 } }, WIZ_STEPS.map(([k, l], i) =>
			h('li', { key: k, className: cx('obc-steps__item', i < at && 'is-done', i === at && 'is-current'), 'aria-current': i === at ? 'step' : undefined }, h('span', { className: 'obc-steps__dot' }), sprintf(__('%1$d. %2$s', 'online-basketball-coach'), i + 1, l))));
		const actions = (...btns) => h('div', { className: 'obc-form__actions', style: { display: 'flex', gap: '10px', flexWrap: 'wrap', alignItems: 'center' } }, ...btns);
		const back = (k) => h(Btn, { kind: 'ghost', disabled: busy, onClick: () => goStep(k) }, '← ' + __('Vorige', 'online-basketball-coach'));
		const tick = (ok, text) => h('li', { className: 'obc-list__row', style: { display: 'flex', gap: '10px', alignItems: 'baseline' } }, h('span', { 'aria-hidden': 'true', style: { color: ok ? 'var(--obc-ok, #2f6e22)' : 'var(--obc-warn, #b44a0f)', fontWeight: 700 } }, ok ? '✓' : '!'), h('span', null, text));
		let body;
		if (step === 'omgeving') {
			const d = ds.data;
			body = h(Card, { title: __('Je omgeving staat klaar', 'online-basketball-coach') },
				ds.error ? h(ErrorNote, { error: ds.error }) : !d ? h(Loading) : h('div', { className: 'obc-stack' },
					h('p', { style: { margin: 0 } }, __('Dit staat al in je omgeving. In de volgende stappen maak je je opleidingsplan en vul je het planbord.', 'online-basketball-coach')),
					h('ul', { className: 'obc-list', style: { margin: 0 } },
						tick(!!d.season, d.season ? sprintf(__('Seizoen %s', 'online-basketball-coach'), d.season.name) : __('Nog geen seizoen', 'online-basketball-coach')),
						tick(d.counts.categories > 0, sprintf(__('%d leeftijdscategorieën', 'online-basketball-coach'), d.counts.categories)),
						tick(d.counts.skills > 0, sprintf(__('%d vaardigheden uit de vaardighedenbank in je bibliotheek', 'online-basketball-coach'), d.counts.skills)),
						tick(d.counts.bank + d.counts.exercises > 0, d.counts.bank + d.counts.exercises > 0 ? sprintf(__('%d oefeningen, gekoppeld aan de vaardigheden', 'online-basketball-coach'), d.counts.bank + d.counts.exercises) : __('Nog geen oefeningen in de oefeningenbank: die zet de sitebeheerder erin. Je ziet ze daarna direct.', 'online-basketball-coach'))),
					actions(h(Btn, { kind: 'primary', onClick: () => goStep('plan') }, __('Volgende: opleidingsplan', 'online-basketball-coach') + ' →'))));
		} else if (step === 'plan') {
			const p = ps.data;
			const tpls = (p && p.templates) || [];
			const has = p && p.versions && p.versions.length > 0;
			const mp = tpls.find((t) => t.key !== 'obc-basis');
			const basis = tpls.find((t) => t.key === 'obc-basis');
			const pick = choice || (basis ? 'obc-basis' : mp ? mp.key : 'later');
			const make = () => {
				if (pick === 'later') { goStep('planbord'); return; }
				setBusy(true); setErr(null);
				api(ctx.base + '/plan', { method: 'POST', data: pick === 'empty' ? {} : { template: pick } }).then((r) => { setBusy(false); note(r.notice || __('Leeg opleidingsplan gemaakt.', 'online-basketball-coach')); reloadPlan(); reloadDash(); goStep('planbord'); }, (e) => { setBusy(false); setErr(e); });
			};
			body = h(Card, { title: __('Start je opleidingsplan', 'online-basketball-coach') },
				ps.error ? h(ErrorNote, { error: ps.error }) : !p ? h(Loading) : has ? h('div', { className: 'obc-stack' },
					h(Alert, { tone: 'ok' }, sprintf(__('Je opleidingsplan staat klaar als concept: %s. Vul de hoofdstukken aan, zet vaardigheden aan of uit en stel het vast onder Opleidingsplan.', 'online-basketball-coach'), p.versions[0].title)),
					actions(back('omgeving'), h(Btn, { kind: 'primary', onClick: () => goStep('planbord') }, __('Volgende: planbord', 'online-basketball-coach') + ' →')))
				: h('div', { className: 'obc-stack' },
					h('p', { style: { margin: 0 } }, __('Kies waarmee je begint. Het wordt een concept: je past alles aan en stelt het daarna vast.', 'online-basketball-coach')),
					h('div', { className: 'obc-stack', role: 'radiogroup', 'aria-label': __('Opleidingsplan', 'online-basketball-coach'), style: { gap: '10px' } },
						basis && h(WizChoice, { name: 'wizplan', value: basis.key, checked: pick === basis.key, onChange: setChoice, title: __('Basisplan (aanbevolen)', 'online-basketball-coach'), text: basis.description }),
						mp && h(WizChoice, { name: 'wizplan', value: mp.key, checked: pick === mp.key, onChange: setChoice, title: sprintf(__('Concept uit %s', 'online-basketball-coach'), mp.short || mp.name), text: __('27 spelprincipes en 25 technieken uit het Masterplan Spelersontwikkeling Basketbal Nederland, elk in de leeftijdscategorie waarin ze worden aangeleerd, plus de Masterplan-oefeningen. Technieken die je al hebt (zoals Cross over dribbel) worden gebruikt, niet dubbel toegevoegd.', 'online-basketball-coach') },
							pick === mp.key && h('div', null, h(Btn, { size: 'sm', kind: 'ghost', 'aria-expanded': showMp, onClick: (e) => { e.preventDefault(); setShowMp(!showMp); } }, showMp ? __('Verberg de vaardigheden', 'online-basketball-coach') : __('Bekijk de vaardigheden die erin komen', 'online-basketball-coach')))),
						h(WizChoice, { name: 'wizplan', value: 'empty', checked: pick === 'empty', onChange: setChoice, title: __('Leeg plan', 'online-basketball-coach'), text: __('Alleen de hoofdstukken; je zet zelf de vaardigheden in het plan.', 'online-basketball-coach') }),
						h(WizChoice, { name: 'wizplan', value: 'later', checked: pick === 'later', onChange: setChoice, title: __('Later', 'online-basketball-coach'), text: __('Sla deze stap over. Je maakt je plan later onder Opleidingsplan, ook vanuit Word.', 'online-basketball-coach') })),
					mp && pick === mp.key && showMp && h(TemplatePreview, { ctx, group: 'masterplan', selectable: false, addLabel: null, showPlanNote: false }),
					h(ErrorNote, { error: err, onClose: () => setErr(null) }),
					actions(back('omgeving'), h(Btn, { kind: 'primary', disabled: busy, onClick: make }, busy ? __('Concept maken…', 'online-basketball-coach') : pick === 'later' ? __('Volgende: planbord', 'online-basketball-coach') + ' →' : __('Plan maken en verder', 'online-basketball-coach') + ' →'))));
		} else if (step === 'planbord') {
			const b = bs.data;
			const cats = b ? b.categories : [];
			const empty = cats.filter((c) => +c.planned === 0 && +c.new > 0);
			const fill = () => {
				setBusy(true); setErr(null);
				api(ctx.base + '/season-plan/basis', { method: 'POST', data: { season_id: season.id, category_ids: empty.map((c) => c.id) } }).then((r) => { setBusy(false); note(r.notice); reloadBasis(); reloadDash(); goStep('klaar'); }, (e) => { setBusy(false); setErr(e); });
			};
			body = h(Card, { title: __('Vul je planbord', 'online-basketball-coach') },
				!season ? h('div', { className: 'obc-stack' }, h(Alert, { tone: 'info' }, __('Er is nog geen seizoen; het planbord vul je later.', 'online-basketball-coach')), actions(back('plan'), h(Btn, { kind: 'primary', onClick: () => goStep('klaar') }, __('Volgende', 'online-basketball-coach') + ' →')))
				: bs.error ? h('div', { className: 'obc-stack' }, h(ErrorNote, { error: bs.error }), actions(back('plan'), h(Btn, { kind: 'primary', onClick: () => goStep('klaar') }, __('Volgende', 'online-basketball-coach') + ' →')))
				: !b ? h(Loading) : h('div', { className: 'obc-stack' },
					h('p', { style: { margin: 0 } }, __('Het planbord verdeelt per leeftijdscategorie de vaardigheden over de blokken van het seizoen. De basisplanning zet ze in een logische volgorde; daarna sleep je ze waar je wilt.', 'online-basketball-coach')),
					h('ul', { className: 'obc-list', style: { margin: 0 } }, cats.map((c) => h('li', { key: c.id, className: 'obc-list__row', style: { display: 'flex', justifyContent: 'space-between', gap: '12px' } },
						h('strong', null, c.name),
						h('span', { className: 'obc-small obc-muted' }, +c.planned > 0 ? sprintf(__('%d vaardigheden ingepland', 'online-basketball-coach'), c.planned) : sprintf(__('leeg · basisplanning: %d vaardigheden', 'online-basketball-coach'), c.new))))),
					!empty.length && h(Alert, { tone: 'ok' }, sprintf(__('Je planbord is gevuld in %d leeftijdscategorieën. Een vaardigheid die in een oudere categorie terugkomt als herhaling, telt daar opnieuw mee.', 'online-basketball-coach'), cats.filter((c) => +c.planned > 0).length)),
					h(ErrorNote, { error: err, onClose: () => setErr(null) }),
					actions(back('plan'),
						empty.length > 0 && h(Btn, { kind: 'primary', disabled: busy, onClick: fill }, busy ? __('Bezig…', 'online-basketball-coach') : sprintf(__('Basisplanning invullen (%d leeftijdscategorieën)', 'online-basketball-coach'), empty.length)),
						h(Btn, { kind: empty.length ? 'secondary' : 'primary', disabled: busy, onClick: () => goStep('klaar') }, empty.length ? __('Overslaan', 'online-basketball-coach') : __('Volgende', 'online-basketball-coach') + ' →'))));
		} else {
			body = h(Card, { title: __('Je omgeving is klaar', 'online-basketball-coach') },
				h('div', { className: 'obc-stack' },
					notes.length > 0 && h('ul', { style: { margin: 0, paddingLeft: '20px' } }, notes.map((t, i) => h('li', { key: i }, t))),
					h('p', { style: { margin: 0 } }, __('Zo ga je verder:', 'online-basketball-coach')),
					h('ul', { className: 'obc-list' },
						[['teams', __('Maak je eerste team aan', 'online-basketball-coach'), __('met trainingstijden en locatie; trainingen en playbooks horen bij een team.', 'online-basketball-coach')],
							['opleidingsplan', __('Bekijk je opleidingsplan', 'online-basketball-coach'), __('vul de hoofdstukken aan, zet vaardigheden in of uit per leeftijdscategorie en stel het vast.', 'online-basketball-coach')],
							['planbord', __('Bekijk het planbord', 'online-basketball-coach'), __('verschuif vaardigheden tussen de blokken en zet vakantieweken uit.', 'online-basketball-coach')],
							['oefeningen', __('Ga naar de oefeningen', 'online-basketball-coach'), __('per vaardigheid de oefeningen uit de oefeningenbank, of maak je eigen.', 'online-basketball-coach')]].map(([k, l, t]) =>
							h('li', { key: k, className: 'obc-list__row' }, h('a', { href: '#/' + k, className: 'obc-link' }, l), h('span', { className: 'obc-muted obc-small' }, t)))),
					actions(back('planbord'), h(Btn, { kind: 'primary', onClick: () => go('dashboard') }, __('Naar het dashboard', 'online-basketball-coach')))));
		}
		return h(Page, { eyebrow: __('Inrichten', 'online-basketball-coach'), title: __('Je omgeving inrichten', 'online-basketball-coach') }, h('div', { className: 'obc-stack' }, stepper, body));
	}

	/* ---------- dashboard ---------- */

	const MODULES = [
		['opleidingsplan', __('Opleidingsplan', 'online-basketball-coach'), __('Je visie, leerlijnen en vaardigheden per leeftijdscategorie, in versies per seizoen.', 'online-basketball-coach')],
		['vaardigheden', __('Vaardigheden', 'online-basketball-coach'), __('De bibliotheek: techniek, spelinzicht, fysiek en houding, met leerpunten, video en diagrammen.', 'online-basketball-coach')],
		['oefeningen', __('Oefeningen', 'online-basketball-coach'), __('Oefenstof per spelmoment met de tekentool, gekoppeld aan vaardigheden en leeftijden.', 'online-basketball-coach')],
		['trainingen', __('Trainingen', 'online-basketball-coach'), __('Stel een training samen in blokken, print hem of gebruik hem op je tablet in de zaal.', 'online-basketball-coach')],
		['playbook', __('Playbooks', 'online-basketball-coach'), __('Plays per team, stap voor stap getekend en met een link te delen met je spelers.', 'online-basketball-coach')],
	];

	function Dashboard({ ctx }) {
		const [s] = useLoad(() => api(ctx.base + '/dashboard'), [ctx.clubId]);
		const d = s.data;
		const first = ctx.me.user.name.split(' ')[0];
		return h(Page, { eyebrow: d && d.season ? sprintf(__('Seizoen %s', 'online-basketball-coach'), d.season.name) : null, title: sprintf(__('Hoi %s', 'online-basketball-coach'), first) },
			s.error ? h(ErrorNote, { error: s.error }) : !d ? h(Loading) : h(Fragment, null,
				h('div', { className: 'obc-stats' },
					[CFG.leerlijn ? ['leerlijn', d.counts.goals, __('leerdoelen', 'online-basketball-coach')] : ['vaardigheden', d.counts.skills, __('vaardigheden', 'online-basketball-coach')], ['oefeningen', d.counts.exercises + (d.counts.bank || 0), __('oefeningen', 'online-basketball-coach')], ['trainingen', d.counts.trainings, __('trainingen', 'online-basketball-coach')], ['playbook', d.counts.plays, __('plays', 'online-basketball-coach')], ['teams', d.counts.teams, __('teams', 'online-basketball-coach')]].map(([k, n, l]) =>
						h('a', { key: k, href: '#/' + k, className: 'obc-stat' }, h('strong', null, n), h('span', null, l)))),
				!d.plan && ctx.can('document.write') && h(Alert, { tone: 'info' }, h('strong', null, __('Begin met je opleidingsplan.', 'online-basketball-coach')), ' ', (CFG.nbb ? __('Richt je omgeving in: start een concept uit het Masterplan Spelersontwikkeling.', 'online-basketball-coach') : __('Richt je omgeving in en begin met je opleidingsplan.', 'online-basketball-coach')), ' ', h('a', { href: '#/start' }, __('Omgeving inrichten →', 'online-basketball-coach'))),
				!d.counts.teams && ctx.can('team.write') && h(Alert, { tone: 'info' }, h('strong', null, __('Maak je eerste team aan.', 'online-basketball-coach')), ' ', __('Trainingen en playbooks horen bij een team dat jij traint.', 'online-basketball-coach'), ' ', h('a', { href: '#/teams' }, __('Naar teams →', 'online-basketball-coach'))),
				h('div', { className: 'obc-dash' },
					h(Card, { title: __('Komende trainingen', 'online-basketball-coach'), aside: h('a', { href: '#/trainingen', className: 'obc-small' }, __('Alle trainingen', 'online-basketball-coach')) },
						d.next.length ? h('ul', { className: 'obc-list' }, d.next.map((t) => h('li', { key: t.id, className: 'obc-list__row' },
							h('a', { href: '#/trainingen/' + t.id, className: 'obc-link' }, fmtDate(t.date) + (t.start_time ? ' · ' + t.start_time : '')),
							h('span', { className: 'obc-muted obc-small' }, [t.team, t.title].filter(Boolean).join(' · ')))))
							: h(Empty, null, d.my_teams.length ? __('Nog geen trainingen gepland. Maak er een onder Trainingen.', 'online-basketball-coach') : __('Je hebt nog geen team.', 'online-basketball-coach'))),
					h(Card, { title: __('Opleidingsplan', 'online-basketball-coach') },
						d.plan ? h('div', { className: 'obc-stack' },
							h('div', null, h('strong', null, d.plan.title), ' ', h(Badge, { tone: d.plan.status === 'adopted' ? 'ok' : 'neutral' }, PLAN_STATE[d.plan.status])),
							h('a', { href: '#/opleidingsplan', className: 'obc-link' }, __('Openen →', 'online-basketball-coach')))
							: h(Empty, null, __('Er is nog geen opleidingsplan.', 'online-basketball-coach'))),
					d.wiki && d.wiki.length > 0 && h(Card, { title: __('Nieuwe wiki’s', 'online-basketball-coach'), aside: h('a', { href: '#/wiki', className: 'obc-small' }, __('Naar de wiki', 'online-basketball-coach')) },
						h('ul', { className: 'obc-list obc-dashwiki' }, d.wiki.map((w) => h('li', { key: w.id, className: 'obc-list__row obc-dashwiki__row' },
							h('span', { className: 'obc-dashwiki__head' },
								h('a', { href: '#/wiki/' + w.id, className: 'obc-link obc-dashwiki__title' }, w.title),
								w.new ? h(Badge, { tone: 'ok' }, __('Nieuw', 'online-basketball-coach')) : w.changed ? h(Badge, { tone: 'neutral' }, __('Bijgewerkt', 'online-basketball-coach')) : null),
							w.excerpt && h('span', { className: 'obc-dashwiki__text' }, w.excerpt),
							h('span', { className: 'obc-muted obc-small' }, [fmtDate(w.updated_at), w.by].filter(Boolean).join(' · ')))))),
					d.my_teams.length > 0 && h(Card, { title: __('Mijn teams', 'online-basketball-coach') },
						h('ul', { className: 'obc-list' }, d.my_teams.map((t) => h('li', { key: t.id, className: 'obc-list__row' }, h('strong', null, t.name),
							h('span', { className: 'obc-inline' }, h('a', { href: '#/trainingen', className: 'obc-small' }, __('Trainingen', 'online-basketball-coach')), h('a', { href: '#/playbook', className: 'obc-small' }, __('Playbook', 'online-basketball-coach')))))))),
				h('div', { className: 'obc-modules' }, (CFG.leerlijn ? MODULES.map((m) => (m[0] === 'vaardigheden' ? ['leerlijn', __('Leerlijn', 'online-basketball-coach'), __('Kies per leeftijd een thema en leerdoel en vind passende oefeningen, van aanleren tot verbeteren.', 'online-basketball-coach')] : m)) : MODULES).map(([k, t, text]) => h('a', { key: k, href: '#/' + k, className: 'obc-module' }, h('strong', null, t), h('span', null, text))))));
	}

	/* ---------- template skills (Masterplan, vaardighedenbank): preview, choose, add ---------- */

	const TPL_GROUPS = {
		masterplan: [__('Masterplan Spelersontwikkeling', 'online-basketball-coach'), __('De 27 spelprincipes en 25 technieken uit het Masterplan Spelersontwikkeling Basketbal Nederland, elk in de leeftijdscategorie waarin ze worden aangeleerd en herhaald in de oudere categorieën.', 'online-basketball-coach')],
		techniek: [__('Masterplan-technieken', 'online-basketball-coach'), __('De 25 technische vaardigheden uit het Masterplan (dribbelen, passen, afronden, schieten, zonder bal, verdedigen, rebounden), met de leeftijd waarin ze worden aangeleerd en wat per leeftijd de bedoeling is.', 'online-basketball-coach')],
		central: [__('Centrale bank', 'online-basketball-coach'), __('Vaardigheden uit de centrale bank van de site: de vaardigheden van onlinebasketballcoach.nl en wat de sitebeheerder zelf toevoegt (met het Masterplan geladen ook de Masterplan-vaardigheden). Wijzigt de sitebeheerder een vaardigheid, dan volgt jouw kopie zolang je die zelf niet aanpast.', 'online-basketball-coach')],
		obc: [__('Vaardighedenbank onlinebasketballcoach.nl', 'online-basketball-coach'), __('Vaardigheden van onlinebasketballcoach.nl met uitleg, leerpunten, video’s en afbeeldingen, per leeftijdscategorie en gekoppeld aan de spelprincipes en technieken van het Masterplan.', 'online-basketball-coach')],
	};

	/** Pictures that live elsewhere, fetched one by one after an import. Resolves with the number that failed. */
	const runImageJobs = (ctx, jobs, onStep) => {
		const tasks = []; (jobs || []).forEach((j) => j.urls.forEach((u) => tasks.push([j, u])));
		let n = 0, failed = 0;
		if (onStep && tasks.length) onStep(0, tasks.length);
		return tasks.reduce((p, [j, u]) => p.then(() => docReq(ctx, '/skills/' + j.skill_id + '/media', 'POST', { remote_url: u }).then(() => null, (e) => { if (!e || e.code !== 'media_exists') failed++; }).then(() => { n++; if (onStep) onStep(n, tasks.length); })), Promise.resolve()).then(() => ({ total: tasks.length, failed }));
	};

	/**
	 * What a template group brings before anything changes: every skill with category, age, content and whether the
	 * library has it already. selectable: pick which new ones are added (all by default). addLabel: null = no add button.
	 */
	function TemplatePreview({ ctx, group, selectable = true, addLabel, extra, showPlanNote = true, onAdded }) {
		const [s] = useLoad(() => api(ctx.base + '/skills/template?group=' + group), [ctx.clubId, group]);
		const [picked, setPicked] = useState(null);
		const [q, setQ] = useState('');
		const [type, setType] = useState('');
		const [age, setAge] = useState('');
		const [busy, setBusy] = useState(false);
		const [prog, setProg] = useState(null);
		const [err, setErr] = useState(null);
		if (s.error) return h(ErrorNote, { error: s.error });
		if (!s.data) return h(Loading);
		const d = s.data;
		const fresh = d.items.filter((x) => !x.exists).map((x) => x.title);
		const sel = picked || fresh;
		const types = Array.from(new Set(d.items.map((x) => (x.type ? x.type.name : '')).filter(Boolean))).sort();
		const ages = Array.from(new Set(d.items.map((x) => x.start).filter(Boolean)));
		const ql = q.trim().toLowerCase();
		const rows = d.items.filter((x) => (!type || (x.type && x.type.name === type)) && (!age || x.start === age) && (!ql || (x.title + ' ' + x.tags.join(' ') + ' ' + x.excerpt).toLowerCase().indexOf(ql) >= 0));
		const visibleFresh = rows.filter((x) => !x.exists).map((x) => x.title);
		const allOn = visibleFresh.length > 0 && visibleFresh.every((t) => sel.indexOf(t) >= 0);
		const toggle = (t) => setPicked(sel.indexOf(t) >= 0 ? sel.filter((x) => x !== t) : sel.concat([t]));
		const toggleAll = () => setPicked(allOn ? sel.filter((t) => visibleFresh.indexOf(t) < 0) : sel.concat(visibleFresh.filter((t) => sel.indexOf(t) < 0)));
		const count = (k) => d.items.filter((x) => x[k] > 0).length;
		const add = () => {
			setBusy(true); setErr(null);
			api(ctx.base + '/skills/template', { method: 'POST', data: { group, titles: sel } }).then((r) => {
				runImageJobs(ctx, r.image_jobs, (n, t) => setProg([n, t])).then(({ total, failed }) => {
					setBusy(false); setProg(null);
					onAdded(r, r.notice + (failed ? ' ' + sprintf(__('%1$d van %2$d afbeeldingen konden niet worden opgehaald; voeg ze zo nodig zelf toe.', 'online-basketball-coach'), failed, total) : ''));
				});
			}, (e) => { setBusy(false); setErr(e); });
		};
		const content = (x) => [x.points && plural(x.points, __('%d leerpunt', 'online-basketball-coach'), __('%d leerpunten', 'online-basketball-coach')), x.videos && plural(x.videos, __('%d video', 'online-basketball-coach'), __('%d video’s', 'online-basketball-coach')), x.images && plural(x.images, __('%d afbeelding', 'online-basketball-coach'), __('%d afbeeldingen', 'online-basketball-coach'))].filter(Boolean).join(' · ') || '—';
		return h('div', { className: 'obc-stack' },
			h('div', { style: { display: 'flex', gap: '8px', flexWrap: 'wrap' } },
				h(Badge, { tone: 'ok' }, plural(fresh.length, __('%d nieuw', 'online-basketball-coach'), __('%d nieuw', 'online-basketball-coach'))),
				d.items.length > fresh.length && h(Badge, { tone: 'neutral' }, plural(d.items.length - fresh.length, __('%d staat al in je bibliotheek', 'online-basketball-coach'), __('%d staan al in je bibliotheek', 'online-basketball-coach'))),
				count('videos') > 0 && h(Badge, { tone: 'info' }, plural(count('videos'), __('%d met video', 'online-basketball-coach'), __('%d met video', 'online-basketball-coach'))),
				count('images') > 0 && h(Badge, { tone: 'info' }, plural(count('images'), __('%d met afbeeldingen', 'online-basketball-coach'), __('%d met afbeeldingen', 'online-basketball-coach')))),
			showPlanNote && h('p', { className: 'obc-hint' }, d.draft ? sprintf(__('Nieuwe vaardigheden komen ook in je concept “%s”, in de leeftijdscategorie die erbij staat.', 'online-basketball-coach'), d.draft.title) : __('Er is nog geen concept-opleidingsplan: de vaardigheden komen alleen in je bibliotheek. Start eerst een concept als je ze meteen per leeftijdscategorie wilt inplannen.', 'online-basketball-coach'),
				' ', __('Vaardigheden die al in je bibliotheek staan, blijven zoals ze zijn.', 'online-basketball-coach'),
				d.new_types.length > 0 && (' ' + sprintf(__('Nieuwe vaardigheidscategorie: %s.', 'online-basketball-coach'), d.new_types.join(', ')))),
			h('div', { style: { display: 'flex', gap: '10px', flexWrap: 'wrap', alignItems: 'center' } },
				h('input', { className: 'obc-input', type: 'search', value: q, onChange: (e) => setQ(e.target.value), placeholder: __('Zoek op naam, tag of tekst', 'online-basketball-coach'), 'aria-label': __('Zoeken', 'online-basketball-coach'), style: { maxWidth: '280px' } }),
				types.length > 1 && h('select', { className: 'obc-input', value: type, onChange: (e) => setType(e.target.value), 'aria-label': __('Categorie', 'online-basketball-coach'), style: { maxWidth: '220px' } }, h('option', { value: '' }, __('Alle categorieën', 'online-basketball-coach')), types.map((t) => h('option', { key: t, value: t }, t))),
				ages.length > 1 && h('select', { className: 'obc-input', value: age, onChange: (e) => setAge(e.target.value), 'aria-label': __('Leeftijdscategorie', 'online-basketball-coach'), style: { maxWidth: '200px' } }, h('option', { value: '' }, __('Alle leeftijden', 'online-basketball-coach')), ages.map((t) => h('option', { key: t, value: t }, t))),
				h('span', { className: 'obc-muted obc-small' }, rows.length === d.items.length ? plural(rows.length, __('%d vaardigheid', 'online-basketball-coach'), __('%d vaardigheden', 'online-basketball-coach')) : sprintf(__('%1$d van %2$d', 'online-basketball-coach'), rows.length, d.items.length))),
			h(Card, { pad: false }, h(Table, {
				rowKey: (r) => r.title, rows, empty: __('Geen vaardigheden gevonden.', 'online-basketball-coach'),
				columns: [
					selectable && { key: 'pick', label: h('input', { type: 'checkbox', checked: allOn, disabled: !visibleFresh.length || busy, onChange: toggleAll, 'aria-label': __('Alle nieuwe vaardigheden kiezen', 'online-basketball-coach'), style: { width: '18px', height: '18px', margin: 0 } }), render: (r) => h('input', { type: 'checkbox', checked: !r.exists && sel.indexOf(r.title) >= 0, disabled: r.exists || busy, onChange: () => toggle(r.title), 'aria-label': r.title, style: { width: '18px', height: '18px', margin: 0 } }) },
					{ key: 'title', label: __('Vaardigheid', 'online-basketball-coach'), render: (r) => h('div', { style: { display: 'flex', flexDirection: 'column', gap: '3px', maxWidth: '560px' } },
						h('strong', null, r.title),
						r.excerpt && h('span', { className: 'obc-small obc-muted' }, r.excerpt),
						r.tags.length > 0 && h('span', { className: 'obc-small obc-muted' }, r.tags.map((t) => '#' + t).join(' ')),
						r.related.length > 0 && h('span', { className: 'obc-small obc-muted' }, sprintf(__('Hoort bij: %s', 'online-basketball-coach'), r.related.join(', ')))) },
					{ key: 'type', label: __('Categorie', 'online-basketball-coach'), render: (r) => typePill(r.type) },
					{ key: 'start', label: __('Leeftijd', 'online-basketball-coach'), render: (r) => h('span', { className: 'obc-small', style: { whiteSpace: 'nowrap' }, title: r.repeats ? sprintf(__('Begint in %1$s, herhaald in %2$d oudere categorieën', 'online-basketball-coach'), r.start, r.repeats) : undefined }, r.start ? r.start + (r.repeats ? ' · ↻ ' + r.repeats : '') : '—') },
					{ key: 'content', label: __('Inhoud', 'online-basketball-coach'), render: (r) => h('span', { className: 'obc-small obc-muted' }, content(r)) },
					{ key: 'state', label: __('Status', 'online-basketball-coach'), render: (r) => h(Badge, { tone: r.exists ? 'neutral' : 'ok' }, r.exists ? __('Staat er al', 'online-basketball-coach') : __('Nieuw', 'online-basketball-coach')) },
				].filter(Boolean),
			})),
			h(ErrorNote, { error: err, onClose: () => setErr(null) }),
			(addLabel !== null || extra) && h('div', { className: 'obc-form__actions', style: { display: 'flex', gap: '10px', alignItems: 'center', flexWrap: 'wrap', position: 'sticky', bottom: 0, background: 'var(--obc-paper)', padding: '12px 0', borderTop: '1px solid var(--obc-line)' } },
				addLabel !== null && h(Btn, { kind: 'primary', disabled: busy || !sel.length, onClick: add }, busy ? (prog ? sprintf(__('Afbeeldingen ophalen: %1$d van %2$d…', 'online-basketball-coach'), prog[0], prog[1]) : __('Toevoegen…', 'online-basketball-coach')) : sprintf(addLabel || __('%d vaardigheden toevoegen', 'online-basketball-coach'), sel.length)),
				extra));
	}

	/* ---------- vaardigheden (bibliotheek als eigen module) ---------- */

	function Skills({ ctx }) {
		const [s] = useLoad(() => api(ctx.base + '/plan'), [ctx.clubId]);
		const page = (body) => h(Page, { title: __('Vaardigheden', 'online-basketball-coach') }, body);
		if (s.error) return page(h(ErrorNote, { error: s.error }));
		if (!s.data) return page(h(Loading));
		const d = s.data;
		if (d.can_edit || d.can_skills) return page(h(SkillLibraryView, { ctx, filter: null }));
		if (d.current) return page(h(PlanSkillList, { ctx, id: d.current.id, filter: null }));
		return page(h(Card, null, h(Empty, null, __('Er zijn nog geen vaardigheden. Ze verschijnen zodra het opleidingsplan is vastgesteld.', 'online-basketball-coach'))));
	}

	/* ---------- teams ---------- */

	function TeamsScreen({ ctx }) {
		const [s, reload, set] = useLoad(() => api(ctx.base + '/teams' + qs({ season_id: ctx.seasonId || '' })), [ctx.clubId, ctx.seasonId]);
		const [edit, setEdit] = useState(null);
		const [err, setErr] = useState(null);
		const d = s.data;
		const page = (body) => h(Page, { eyebrow: d && d.season ? sprintf(__('Seizoen %s', 'online-basketball-coach'), d.season.name) : null, title: __('Teams', 'online-basketball-coach'), actions: d && d.can_manage && !edit && h(Btn, { kind: 'primary', onClick: () => setEdit({}) }, __('+ Team', 'online-basketball-coach')) }, body);
		if (s.error) return page(h(ErrorNote, { error: s.error }));
		if (!d) return page(h(Loading));
		const replace = (item) => set(Object.assign({}, d, { items: d.items.map((t) => (t.id === item.id ? item : t)) }));
		return page(h(Fragment, null,
			h(ErrorNote, { error: err, onClose: () => setErr(null) }),
			edit && h(TeamForm2, { ctx, d, team: edit.id ? edit : null, onDone: () => { setEdit(null); reload(); ctx.reloadMe(); }, onCancel: () => setEdit(null) }),
			!d.items.length ? h(Card, null, h(Empty, null, __('Nog geen teams in dit seizoen. Maak een team aan voor elke groep die je traint.', 'online-basketball-coach')))
				: h('div', { className: 'obc-teamgrid' }, d.items.filter((t) => !edit || t.id !== edit.id).map((t) => h(TeamCard, { key: t.id, ctx, d, t, onEdit: () => setEdit(t), onChange: replace, onError: setErr, onDeleted: () => { reload(); ctx.reloadMe(); } })))));
	}

	const WEEKDAYS = [[1, __('Maandag', 'online-basketball-coach')], [2, __('Dinsdag', 'online-basketball-coach')], [3, __('Woensdag', 'online-basketball-coach')], [4, __('Donderdag', 'online-basketball-coach')], [5, __('Vrijdag', 'online-basketball-coach')], [6, __('Zaterdag', 'online-basketball-coach')], [7, __('Zondag', 'online-basketball-coach')]];
	const WD_SHORT = { 1: __('ma', 'online-basketball-coach'), 2: __('di', 'online-basketball-coach'), 3: __('wo', 'online-basketball-coach'), 4: __('do', 'online-basketball-coach'), 5: __('vr', 'online-basketball-coach'), 6: __('za', 'online-basketball-coach'), 7: __('zo', 'online-basketball-coach') };
	const NEW_LOC = '__new';

	function TeamForm2({ ctx, d, team, onDone, onCancel }) {
		const [f, bind] = useForm(team ? { name: team.name, category_id: team.category ? team.category.id : '', level: team.level || '' } : { name: '', category_id: '', level: '' });
		const last = (team && team.sessions[0]) || null;
		const blank = () => ({ weekday: 2, start_time: '18:00', end_time: '19:30', location_id: last && last.location ? String(last.location.id) : (d.locations[0] ? String(d.locations[0].id) : (d.locations.length ? '' : NEW_LOC)), location_name: '' });
		const [rows, setRows] = useState(team ? team.sessions.map((x) => ({ weekday: x.weekday, start_time: x.start_time, end_time: x.end_time, location_id: x.location ? String(x.location.id) : '', location_name: '' })) : [blank()]);
		const setRow = (i, k, v) => setRows(rows.map((r, n) => (n === i ? Object.assign({}, r, { [k]: v }) : r)));
		const sessions = rows.map((r) => ({ weekday: +r.weekday, start_time: r.start_time, end_time: r.end_time, location_id: r.location_id && r.location_id !== NEW_LOC ? +r.location_id : null, location_name: r.location_id === NEW_LOC ? r.location_name : '' }));
		const [submit, busy, error] = useSubmit(() => api(ctx.base + '/teams' + (team ? '/' + team.id : ''), { method: team ? 'PATCH' : 'POST', data: Object.assign({}, f, { category_id: f.category_id || null, season_id: ctx.seasonId, sessions }) }), onDone);
		const cats = d.categories.slice().sort((a, b) => a.age_max - b.age_max || a.age_min - b.age_min);
		const locs = byName(d.locations);
		return h(Card, { title: team ? sprintf(__('%s bewerken', 'online-basketball-coach'), team.name) : __('Nieuw team', 'online-basketball-coach') },
			h(FormGrid, { onSubmit: submit, onCancel, busy, error, submitLabel: team ? __('Opslaan', 'online-basketball-coach') : __('Toevoegen', 'online-basketball-coach') },
				h(Field, { label: __('Naam', 'online-basketball-coach') }, h('input', Object.assign({ className: 'obc-input', required: true, maxLength: 120, placeholder: __('Bijv. U14-1', 'online-basketball-coach') }, bind('name')))),
				h(Field, { label: __('Leeftijdscategorie', 'online-basketball-coach') }, h('select', Object.assign({ className: 'obc-input' }, bind('category_id')), h('option', { value: '' }, '—'), cats.map((c) => h('option', { key: c.id, value: c.id }, c.name)))),
				h(Field, { label: __('Niveau (optioneel)', 'online-basketball-coach') }, h('input', Object.assign({ className: 'obc-input', maxLength: 60, placeholder: __('Bijv. 2e divisie', 'online-basketball-coach') }, bind('level')))),
				h('div', { className: 'obc-field obc-field--wide' },
					h('span', { className: 'obc-field__label' }, __('Trainingstijden en locatie', 'online-basketball-coach')),
					h('div', { className: 'obc-sessions' },
						rows.map((r, i) => h('div', { key: i, className: 'obc-session' },
							h('select', { className: 'obc-input', value: r.weekday, onChange: (e) => setRow(i, 'weekday', e.target.value), 'aria-label': __('Dag', 'online-basketball-coach') }, WEEKDAYS.map(([k, l]) => h('option', { key: k, value: k }, l))),
							h('input', { className: 'obc-input', type: 'time', required: true, value: r.start_time, onChange: (e) => setRow(i, 'start_time', e.target.value), 'aria-label': __('Van', 'online-basketball-coach') }),
							h('span', { className: 'obc-muted', 'aria-hidden': true }, '–'),
							h('input', { className: 'obc-input', type: 'time', required: true, value: r.end_time, onChange: (e) => setRow(i, 'end_time', e.target.value), 'aria-label': __('Tot', 'online-basketball-coach') }),
							h('select', { className: 'obc-input', value: r.location_id, onChange: (e) => setRow(i, 'location_id', e.target.value), 'aria-label': __('Locatie', 'online-basketball-coach') },
								h('option', { value: '' }, __('Geen locatie', 'online-basketball-coach')), locs.map((l) => h('option', { key: l.id, value: String(l.id) }, l.name)), h('option', { value: NEW_LOC }, __('+ Nieuwe locatie…', 'online-basketball-coach'))),
							r.location_id === NEW_LOC && h('input', { className: 'obc-input', required: true, maxLength: 120, value: r.location_name, placeholder: __('Naam, bijv. Sporthal De Brug', 'online-basketball-coach'), onChange: (e) => setRow(i, 'location_name', e.target.value), 'aria-label': __('Nieuwe locatie', 'online-basketball-coach') }),
							h('button', { type: 'button', className: 'obc-iconbtn', onClick: () => setRows(rows.filter((x, n) => n !== i)), 'aria-label': sprintf(__('Trainingstijd %d verwijderen', 'online-basketball-coach'), i + 1) }, '×'))),
						h('div', null, h(Btn, { size: 'sm', onClick: () => setRows(rows.concat([Object.assign(blank(), rows.length ? { location_id: rows[rows.length - 1].location_id, location_name: rows[rows.length - 1].location_name, weekday: Math.min(7, +rows[rows.length - 1].weekday + 2), start_time: rows[rows.length - 1].start_time, end_time: rows[rows.length - 1].end_time } : {})])) }, __('+ Trainingstijd', 'online-basketball-coach')))),
					h('span', { className: 'obc-muted obc-small' }, __('Met de trainingstijden stelt Trainingen de volgende datums en tijden voor.', 'online-basketball-coach')))));
	}


	function LocationsAdmin({ ctx }) {
		const [s, , set] = useLoad(() => api(ctx.base + '/locations'), [ctx.clubId]);
		const [f, bind, setF] = useForm({ name: '', address: '' });
		const [err, setErr] = useState(null);
		if (s.error) return h(ErrorNote, { error: s.error });
		if (!s.data) return h(Loading);
		const run = (p, method, data) => api(ctx.base + '/locations' + p, { method, data }).then((r) => { setErr(null); set({ items: r.items }); return r; }, (e) => { setErr(e); throw e; });
		return h('div', { className: 'obc-stack' },
			h('p', { className: 'obc-hint' }, __('Sporthallen en velden waar je traint. Je kiest ze bij de trainingstijden van een team; een nieuwe locatie kun je ook direct daar toevoegen.', 'online-basketball-coach')),
			h(ErrorNote, { error: err, onClose: () => setErr(null) }),
			h(Card, { pad: false }, h(Table, {
				rowKey: (r) => r.id + '|' + r.name + '|' + r.address, rows: s.data.items, empty: __('Nog geen locaties.', 'online-basketball-coach'),
				columns: [
					{ key: 'name', label: __('Naam', 'online-basketball-coach'), render: (r) => h('input', { className: 'obc-input obc-input--sm', defaultValue: r.name, maxLength: 120, 'aria-label': __('Naam', 'online-basketball-coach'), onBlur: (e) => e.target.value.trim() && e.target.value !== r.name && run('/' + r.id, 'PATCH', { name: e.target.value, address: r.address }).catch(() => {}) }) },
					{ key: 'address', label: __('Adres', 'online-basketball-coach'), render: (r) => h('input', { className: 'obc-input obc-input--sm', defaultValue: r.address, maxLength: 190, 'aria-label': __('Adres', 'online-basketball-coach'), onBlur: (e) => e.target.value !== r.address && run('/' + r.id, 'PATCH', { name: r.name, address: e.target.value }).catch(() => {}) }) },
					{ key: 'n', label: __('Trainingstijden', 'online-basketball-coach'), render: (r) => r.sessions },
					{ key: 'act', label: '', render: (r) => h(Btn, { size: 'sm', kind: 'ghost', onClick: () => window.confirm(r.sessions ? sprintf(__('Locatie "%s" verwijderen? %d trainingstijden houden hun tijd, zonder locatie.', 'online-basketball-coach'), r.name, r.sessions) : sprintf(__('Locatie "%s" verwijderen?', 'online-basketball-coach'), r.name)) && run('/' + r.id, 'DELETE').catch(() => {}) }, __('Verwijderen', 'online-basketball-coach')) },
				],
			})),
			h(Card, { title: __('Locatie toevoegen', 'online-basketball-coach') }, h(FormGrid, { onSubmit: () => run('', 'POST', f).then(() => setF({ name: '', address: '' }), () => {}), submitLabel: __('Toevoegen', 'online-basketball-coach') },
				h(Field, { label: __('Naam', 'online-basketball-coach') }, h('input', Object.assign({ className: 'obc-input', required: true, maxLength: 120, placeholder: __('Bijv. Sporthal De Brug', 'online-basketball-coach') }, bind('name')))),
				h(Field, { label: __('Adres (optioneel)', 'online-basketball-coach') }, h('input', Object.assign({ className: 'obc-input', maxLength: 190 }, bind('address')))))));
	}

	function TeamCard({ ctx, d, t, onEdit, onChange, onError, onDeleted }) {
		return h('section', { className: 'obc-card obc-team' },
			h('header', { className: 'obc-team__head' },
				h('div', null, h('h2', { className: 'obc-card__title' }, t.name), h('span', { className: 'obc-muted obc-small' }, [t.category && t.category.name, t.level].filter(Boolean).join(' · ') || __('Geen leeftijdscategorie', 'online-basketball-coach')))),
			h('div', { className: 'obc-team__body' },
				t.sessions.length ? h('ul', { className: 'obc-tsessions' }, t.sessions.map((x) => h('li', { key: x.id }, h('strong', null, WD_SHORT[x.weekday] + ' ' + x.start_time + '–' + x.end_time), x.location && h('span', { className: 'obc-muted' }, ' · ' + x.location.name))))
					: h('p', { className: 'obc-muted obc-small' }, __('Nog geen trainingstijden.', 'online-basketball-coach')),
				h('div', { className: 'obc-team__meta obc-small obc-muted' }, sprintf(__('%1$d trainingen · %2$d plays', 'online-basketball-coach'), t.counts.trainings, t.counts.plays))),
			h('footer', { className: 'obc-team__foot' },
				h('a', { href: '#/trainingen', className: 'obc-small' }, __('Trainingen', 'online-basketball-coach')),
				h('a', { href: '#/playbook', className: 'obc-small' }, __('Playbook', 'online-basketball-coach')),
				h('span', { style: { flex: 1 } }),
				d.can_manage && h(Btn, { size: 'sm', kind: 'ghost', onClick: onEdit }, __('Bewerken', 'online-basketball-coach')),
				d.can_manage && h(Btn, { size: 'sm', kind: 'ghost', onClick: () => destroy(ctx.base + '/teams/' + t.id, sprintf(__('Team "%s" verwijderen? De trainingen en het playbook van dit team gaan ook weg.', 'online-basketball-coach'), t.name)).then(onDeleted, (e) => e && onError(e)) }, __('Verwijderen', 'online-basketball-coach'))));
	}

	/* ---------- beheer ---------- */

	function AdminScreen({ ctx }) {
		const tabs = ctx.club.kind === 'central' ? [['leeftijd', __('Leeftijdscategorieën', 'online-basketball-coach')], ['soorten', __('Vaardigheidscategorieën', 'online-basketball-coach')]] : [['werkruimte', __('Profiel', 'online-basketball-coach')], ['seizoenen', __('Seizoenen', 'online-basketball-coach')], ['locaties', __('Locaties', 'online-basketball-coach')], ['leeftijd', __('Leeftijdscategorieën', 'online-basketball-coach')], ['soorten', __('Vaardigheidscategorieën', 'online-basketball-coach')]];
		const [tab, setTab] = useState(tabs[0] ? tabs[0][0] : null);
		return h(Page, { title: __('Instellingen', 'online-basketball-coach') },
			h(Tabs, { tabs, value: tab, onChange: setTab }),
			tab === 'werkruimte' ? h(WorkspaceSettings, { ctx }) : tab === 'locaties' ? h(LocationsAdmin, { ctx }) : tab === 'seizoenen' ? h(SeasonAdmin, { ctx }) : tab === 'leeftijd' ? h(AgeCategories, { ctx }) : tab === 'soorten' ? h(SkillTypes, { ctx }) : null);
	}

	function WorkspaceSettings({ ctx }) {
		const [s, , set] = useLoad(() => api(ctx.base + '/settings'), [ctx.clubId]);
		const [f, bind, setF] = useForm({ name: '', city: '' });
		const [note, setNote] = useState(null);
		const [err, setErr] = useState(null);
		useEffect(() => { if (s.data) setF({ name: s.data.name, city: s.data.city }); }, [s.data]);
		const [submit, busy, error] = useSubmit(() => api(ctx.base + '/settings', { method: 'PATCH', data: f }), (r) => { set(r); setNote(__('Opgeslagen.', 'online-basketball-coach')); ctx.reloadMe(); });
		if (s.error) return h(ErrorNote, { error: s.error });
		if (!s.data) return h(Loading);
		return h('div', { className: 'obc-stack' },
			note && h(Alert, { tone: 'ok', onClose: () => setNote(null) }, note),
			h(Card, { title: __('Je gegevens', 'online-basketball-coach') },
				h(FormGrid, { onSubmit: submit, busy, error },
					h(Field, { label: __('Naam', 'online-basketball-coach') }, h('input', Object.assign({ className: 'obc-input', required: true, maxLength: 190 }, bind('name')))),
					h(Field, { label: __('Plaats', 'online-basketball-coach') }, h('input', Object.assign({ className: 'obc-input', maxLength: 120 }, bind('city')))))));
	}

	function SeasonAdmin({ ctx }) {
		const [s, reload] = useLoad(() => api(ctx.base + '/seasons'), [ctx.clubId]);
		const [adding, setAdding] = useState(false);
		const [err, setErr] = useState(null);
		const next = (() => { const l = s.data && s.data.items[0]; const y = l ? +l.start_at.slice(0, 4) + 1 : new Date().getFullYear(); return { name: y + '-' + (y + 1), start_at: y + '-08-01', end_at: (y + 1) + '-07-31' }; })();
		const [f, bind, setF] = useForm(next);
		const [submit, busy, error] = useSubmit(() => api(ctx.base + '/seasons', { method: 'POST', data: f }), () => { setAdding(false); reload(); ctx.reloadSeasons(); });
		if (s.error) return h(ErrorNote, { error: s.error });
		if (!s.data) return h(Loading);
		const status = (r, st) => api(ctx.base + '/seasons/' + r.id, { method: 'PATCH', data: { status: st } }).then(() => { reload(); ctx.reloadSeasons(); }, setErr);
		return h('div', { className: 'obc-stack' },
			h('p', { className: 'obc-hint' }, __('Teams, trainingen en playbooks horen bij een seizoen. Een gesloten seizoen is alleen-lezen.', 'online-basketball-coach')),
			h(ErrorNote, { error: err, onClose: () => setErr(null) }),
			adding ? h(Card, { title: __('Nieuw seizoen', 'online-basketball-coach') }, h(FormGrid, { onSubmit: submit, onCancel: () => setAdding(false), busy, error, submitLabel: __('Toevoegen', 'online-basketball-coach') },
				h(Field, { label: __('Naam', 'online-basketball-coach') }, h('input', Object.assign({ className: 'obc-input', required: true }, bind('name')))),
				h(Field, { label: __('Start', 'online-basketball-coach') }, h('input', Object.assign({ className: 'obc-input', type: 'date', required: true }, bind('start_at')))),
				h(Field, { label: __('Einde', 'online-basketball-coach') }, h('input', Object.assign({ className: 'obc-input', type: 'date', required: true }, bind('end_at'))))))
				: h('div', null, h(Btn, { kind: 'primary', onClick: () => { setF(next); setAdding(true); } }, __('+ Seizoen', 'online-basketball-coach'))),
			h(Card, { pad: false }, h(Table, {
				rowKey: (r) => r.id, rows: s.data.items,
				columns: [
					{ key: 'name', label: __('Seizoen', 'online-basketball-coach'), render: (r) => h('strong', null, r.name) },
					{ key: 'period', label: __('Periode', 'online-basketball-coach'), render: (r) => fmtDate(r.start_at) + ' – ' + fmtDate(r.end_at) },
					{ key: 'status', label: __('Status', 'online-basketball-coach'), render: (r) => h(StateBadge, { state: r.status, labels: L.season }) },
					{ key: 'act', label: '', render: (r) => h('span', { className: 'obc-inline' },
						r.status !== 'active' && h(Btn, { size: 'sm', kind: 'ghost', onClick: () => status(r, 'active') }, __('Actief maken', 'online-basketball-coach')),
						r.status !== 'closed' && h(Btn, { size: 'sm', kind: 'ghost', onClick: () => window.confirm(__('Seizoen sluiten? Het wordt alleen-lezen.', 'online-basketball-coach')) && status(r, 'closed') }, __('Sluiten', 'online-basketball-coach'))) },
				],
			})));
	}

	const initials = (n) => String(n || '?').trim().split(/\s+/).filter(Boolean).map((w) => w[0]).filter((c) => /[\p{L}\d]/u.test(c)).slice(0, 2).join('').toUpperCase() || '?';

	/* ---------- help ---------- */

	const HELP_SEEN = 'obc_help_seen';
	const helpSeen = () => { try { return window.localStorage.getItem(HELP_SEEN) || ''; } catch (e) { return ''; } };
	const markHelpSeen = (v) => { try { window.localStorage.setItem(HELP_SEEN, v); } catch (e) { /* private mode */ } };
	const hashParts = () => (window.location.hash || '').replace(/^#\/?/, '').split('/');
	let helpCache = null;
	const loadHelp = (fresh) => { if (!helpCache || fresh) helpCache = api('/help').catch((e) => { helpCache = null; throw e; }); return helpCache; };

	function HelpBody({ item, blocks }) {
		if (item && item.html != null) return h('div', { className: 'obc-prose', dangerouslySetInnerHTML: { __html: item.html } });
		return h('div', { className: 'obc-prose' }, h(HelpBlocks, { blocks: blocks || (item && item.blocks) }));
	}

	function HelpBlocks({ blocks }) {
		return h(Fragment, null, (blocks || []).map((b, i) => (b.h ? h('h3', { key: i }, b.h)
			: b.p ? h('p', { key: i }, b.p)
			: b.ul ? h('ul', { key: i }, b.ul.map((x, n) => h('li', { key: n }, x)))
			: b.ol ? h('ol', { key: i }, b.ol.map((x, n) => h('li', { key: n }, x))) : null)));
	}

	function HelpButton({ screen }) {
		const [open, setOpen] = useState(false);
		const [s] = useLoad(() => loadHelp(), []);
		const ref = useRef(null);
		useEffect(() => {
			if (!open) return undefined;
			const out = (e) => { if (ref.current && !ref.current.contains(e.target)) setOpen(false); };
			const esc = (e) => { if (e.key === 'Escape') setOpen(false); };
			document.addEventListener('mousedown', out); document.addEventListener('keydown', esc);
			return () => { document.removeEventListener('mousedown', out); document.removeEventListener('keydown', esc); };
		}, [open]);
		const d = s.data;
		const sc = d && d.screens[screen];
		const guide = d && sc && d.guides.find((g) => g.key === sc.guide);
		const fresh = d && d.changelog.length && helpSeen() !== d.changelog[0].version;
		const close = () => setOpen(false);
		return h('div', { className: 'obc-pop', ref },
			h('button', { type: 'button', className: cx('obc-pop__btn', open && 'is-open'), 'aria-expanded': open, 'aria-haspopup': 'dialog', 'aria-label': __('Help', 'online-basketball-coach'), title: __('Help', 'online-basketball-coach'), onClick: () => setOpen(!open) },
				'?', fresh && h('span', { className: 'obc-pop__dot', 'aria-label': __('Nieuw', 'online-basketball-coach') })),
			open && h('div', { className: 'obc-pop__panel', role: 'dialog', 'aria-label': __('Help', 'online-basketball-coach') },
				h('div', { className: 'obc-pop__head' }, h('strong', null, sc ? sc.title : __('Help', 'online-basketball-coach'))),
				h('div', { className: 'obc-pop__body' },
					s.error ? h(ErrorNote, { error: s.error }) : !d ? h(Loading) : sc ? h('p', null, sc.intro) : h('p', { className: 'obc-muted' }, __('Kies hieronder een handleiding of stel een vraag.', 'online-basketball-coach')),
					guide && h('a', { href: '#/help/' + guide.key, className: 'obc-link', onClick: close }, sprintf(__('Handleiding: %s', 'online-basketball-coach'), guide.title) + ' →')),
				h('div', { className: 'obc-pop__foot' },
					h('a', { href: '#/help', onClick: close }, __('Handleidingen', 'online-basketball-coach')),
					h('a', { href: '#/help/faq', onClick: close }, __('Veelgestelde vragen', 'online-basketball-coach')),
					h('a', { href: '#/help/nieuw', onClick: close }, fresh ? __('Wat is nieuw', 'online-basketball-coach') + ' •' : __('Wat is nieuw', 'online-basketball-coach')),
					h('a', { href: '#/help/contact/' + screen, onClick: close }, __('Contact', 'online-basketball-coach')),
					d && d.admin && h('a', { href: '#/help/schermen', onClick: close }, __('Tekst aanpassen', 'online-basketball-coach')))));
	}

	function Help({ ctx }) {
		const [s, , setData] = useLoad(() => loadHelp(true), []);
		const [editing, setEditing] = useState(null);
		const [notice, setNotice] = useState(null);
		const parts = hashParts();
		const sub = parts[1] || '';
		const d = s.data;
		const admin = !!(d && d.admin);
		useEffect(() => { if (d && sub === 'nieuw' && d.changelog.length) markHelpSeen(d.changelog[0].version); }, [d, sub]);
		useEffect(() => { setEditing(null); }, [sub]);
		const saved = (r, then) => { helpCache = Promise.resolve(r); setData(r); setEditing(null); if (r.notice) setNotice(r.notice); if (then) then(r); };
		const tabKeys = ['faq', 'nieuw', 'contact'].concat(admin ? ['schermen'] : []);
		const tab = tabKeys.indexOf(sub) >= 0 ? sub : 'handleidingen';
		const tabs = [['handleidingen', __('Handleidingen', 'online-basketball-coach')], ['faq', __('Veelgestelde vragen', 'online-basketball-coach')], ['nieuw', __('Wat is nieuw', 'online-basketball-coach')], ['contact', __('Contact', 'online-basketball-coach')]].concat(admin ? [['schermen', __('Schermteksten', 'online-basketball-coach')]] : []);
		const actions = admin && h('a', { href: d.admin.guides, className: 'obc-link', target: '_blank', rel: 'noopener' }, __('Beheer in WordPress', 'online-basketball-coach'));
		const page = (body) => h(Page, { title: __('Help', 'online-basketball-coach'), actions }, h(Tabs, { tabs, value: tab, onChange: (k) => { window.location.hash = '#/help' + (k === 'handleidingen' ? '' : '/' + k); } }),
			notice && h(Alert, { tone: 'ok', onClose: () => setNotice(null) }, notice), body);
		if (s.error) return page(h(ErrorNote, { error: s.error }));
		if (!d) return page(h(Loading));
		const move = (type, list, i, n) => { const ids = list.map((x) => x.id); const [x] = ids.splice(i, 1); ids.splice(i + n, 0, x); api('/help/order', { method: 'POST', data: { type, ids } }).then((r) => saved(r)); };
		if (tab === 'faq') {
			return page(h('div', { className: 'obc-faq' },
				admin && (editing === 'new-faq' ? h(HelpEditor, { kind: 'faq', onCancel: () => setEditing(null), onSaved: saved }) : h('div', null, h(Btn, { kind: 'primary', onClick: () => setEditing('new-faq') }, __('+ Vraag', 'online-basketball-coach')))),
				d.faq.map((x, i) => editing === 'faq' + x.id
					? h(HelpEditor, { key: x.id, kind: 'faq', item: x, first: i === 0, last: i === d.faq.length - 1, onMove: (n) => move('faq', d.faq, i, n), onCancel: () => setEditing(null), onSaved: saved })
					: h('details', { key: x.id || i, className: 'obc-faq__item' },
						h('summary', null, x.q, admin && x.id && h('button', { type: 'button', className: 'obc-linkbtn obc-faq__edit', onClick: (e) => { e.preventDefault(); e.stopPropagation(); setEditing('faq' + x.id); } }, __('Bewerken', 'online-basketball-coach'))),
						x.html != null ? h(HelpBody, { item: x }) : h('p', null, x.a)))));
		}
		if (tab === 'schermen') return page(h(ScreenTexts, { d, onSaved: saved }));
		if (tab === 'nieuw') {
			const kinds = { nieuw: __('Nieuw', 'online-basketball-coach'), beter: __('Beter', 'online-basketball-coach'), opgelost: __('Opgelost', 'online-basketball-coach') };
			return page(h('div', { className: 'obc-news' }, d.changelog.map((v, vi) => h('article', { key: v.version, className: cx('obc-news__item', vi === 0 && 'is-latest') },
				h('div', { className: 'obc-news__meta' },
					h('span', { className: 'obc-news__version' }, v.version),
					v.date && h('span', { className: 'obc-news__date' }, v.date),
					vi === 0 && h('span', { className: 'obc-news__flag' }, v.version === d.version ? __('Jouw versie', 'online-basketball-coach') : __('Nieuwste', 'online-basketball-coach'))),
				h('div', null,
					v.title && h('h3', { className: 'obc-news__title' }, v.title),
					h('ul', { className: 'obc-news__list' }, v.items.map((x, n) => {
						const it = typeof x === 'string' ? { text: x } : x;
						const kind = kinds[it.type] ? it.type : 'nieuw';
						return h('li', { key: n }, h('span', { className: 'obc-news__tag obc-news__tag--' + kind }, kinds[kind]), h('span', null, it.text));
					}))))),
				h('p', { className: 'obc-news__foot' }, sprintf(__('Je werkt met versie %s.', 'online-basketball-coach'), d.version))));
		}
		if (tab === 'contact') return page(h(SupportForm, { ctx, from: parts.slice(2).join('/') }));
		const guide = d.guides.find((g) => g.key === sub) || d.guides[0];
		const gi = guide ? d.guides.indexOf(guide) : -1;
		const nav = h('nav', { className: 'obc-helpnav', 'aria-label': __('Handleidingen', 'online-basketball-coach') },
			d.guides.map((g) => h('a', { key: g.key, href: '#/help/' + g.key, className: cx('obc-helpnav__item', guide && g.key === guide.key && editing !== 'new-guide' && 'is-active'), 'aria-current': guide && g.key === guide.key ? 'page' : undefined }, g.title)),
			admin && h('button', { type: 'button', className: 'obc-helpnav__add', onClick: () => setEditing('new-guide') }, __('+ Handleiding', 'online-basketball-coach')));
		const body = editing === 'new-guide'
			? h(HelpEditor, { kind: 'guide', onCancel: () => setEditing(null), onSaved: (r) => saved(r, (x) => { if (x.saved_key) window.location.hash = '#/help/' + x.saved_key; }) })
			: !guide ? h(Empty, null, __('Er zijn nog geen handleidingen.', 'online-basketball-coach'))
			: editing === 'guide' + guide.id
				? h(HelpEditor, { key: guide.id, kind: 'guide', item: guide, first: gi === 0, last: gi === d.guides.length - 1, onMove: (n) => move('guide', d.guides, gi, n), onCancel: () => setEditing(null), onSaved: saved })
				: h(Card, { title: guide.title, aside: admin && guide.id && h(Btn, { size: 'sm', onClick: () => setEditing('guide' + guide.id) }, __('Bewerken', 'online-basketball-coach')) },
					h('div', { style: { maxWidth: '70ch' } }, h(HelpBody, { item: guide })));
		return page(h('div', { className: 'obc-helpgrid' }, nav, body));
	}

	/** Site administrator: write or change a guide (title + text) or a question (question + answer). */
	function HelpEditor({ kind, item, first, last, onMove, onCancel, onSaved }) {
		const faq = kind === 'faq';
		const [title, setTitle] = useState(item ? (faq ? item.q : item.title) : '');
		const [html, setHtml] = useState(item ? (item.html != null ? item.html : exHtml(item.a || '')) : '');
		const base = faq ? '/help/faq' : '/help/guides';
		const [submit, busy, error] = useSubmit(() => api(base + (item ? '/' + item.id : ''), { method: item ? 'PATCH' : 'POST', data: faq ? { q: title, html } : { title, html } }), onSaved);
		const del = () => window.confirm(faq ? __('Deze vraag verwijderen?', 'online-basketball-coach') : sprintf(__('Handleiding "%s" verwijderen?', 'online-basketball-coach'), item.title)) && api(base + '/' + item.id, { method: 'DELETE' }).then(onSaved, () => null);
		return h(Card, { title: item ? (faq ? __('Vraag bewerken', 'online-basketball-coach') : __('Handleiding bewerken', 'online-basketball-coach')) : (faq ? __('Nieuwe vraag', 'online-basketball-coach') : __('Nieuwe handleiding', 'online-basketball-coach')),
			aside: item && onMove && h('span', { className: 'obc-inline' },
				h(Btn, { size: 'sm', kind: 'ghost', disabled: first, onClick: () => onMove(-1), title: __('Eén plek omhoog', 'online-basketball-coach') }, '↑ ' + __('Eerder', 'online-basketball-coach')),
				h(Btn, { size: 'sm', kind: 'ghost', disabled: last, onClick: () => onMove(1), title: __('Eén plek omlaag', 'online-basketball-coach') }, '↓ ' + __('Later', 'online-basketball-coach'))) },
			h('div', { className: 'obc-stack', style: { maxWidth: '80ch' } },
				h(ErrorNote, { error }),
				h(Field, { label: faq ? __('Vraag', 'online-basketball-coach') : __('Titel', 'online-basketball-coach') }, h('input', { className: 'obc-input', value: title, maxLength: 200, autoFocus: !item, onChange: (e) => setTitle(e.target.value) })),
				h(RichField, { label: faq ? __('Antwoord', 'online-basketball-coach') : __('Tekst', 'online-basketball-coach'), value: html, onChange: setHtml, placeholder: faq ? __('Het antwoord, kort en concreet.', 'online-basketball-coach') : __('Gebruik Subkop voor tussenkoppen en lijsten voor stappen.', 'online-basketball-coach') }),
				h('div', { className: 'obc-inline', style: { flexWrap: 'wrap' } },
					h(Btn, { kind: 'primary', disabled: busy || !title.trim(), onClick: submit }, busy ? __('Opslaan…', 'online-basketball-coach') : __('Opslaan', 'online-basketball-coach')),
					h(Btn, { kind: 'ghost', onClick: onCancel }, __('Annuleren', 'online-basketball-coach')),
					h('span', { style: { flex: 1 } }),
					item && h(Btn, { kind: 'danger', onClick: del }, __('Verwijderen', 'online-basketball-coach'))),
				item && item.edit && h('a', { href: item.edit, className: 'obc-link obc-small', target: '_blank', rel: 'noopener' }, __('Uitgebreider bewerken in WordPress (revisies, concept)', 'online-basketball-coach'))));
	}

	/** Site administrator: the text behind the ?-button of every screen, and which guide it links to. */
	function ScreenTexts({ d, onSaved }) {
		const keys = Object.keys(d.defaults || d.screens);
		const [f, setF] = useState(() => { const o = {}; keys.forEach((k) => { o[k] = { intro: d.screens[k] ? d.screens[k].intro : '', guide: d.screens[k] ? d.screens[k].guide : '' }; }); return o; });
		const setK = (k, patch) => setF(Object.assign({}, f, { [k]: Object.assign({}, f[k], patch) }));
		const [submit, busy, error] = useSubmit(() => api('/help/screens', { method: 'PUT', data: { screens: f } }), onSaved);
		const def = (k) => (d.defaults && d.defaults[k]) || {};
		return h('div', { className: 'obc-stack', style: { maxWidth: '980px' } },
			h('p', { className: 'obc-hint', style: { margin: 0 } }, __('Elk scherm heeft rechtsboven een vraagteken met een korte uitleg en een link naar een handleiding. Maak een veld leeg om de standaardtekst terug te zetten.', 'online-basketball-coach')),
			h(ErrorNote, { error }),
			h(Card, { pad: false }, h('div', { className: 'obc-screens' }, keys.map((k) => h('div', { key: k, className: 'obc-screens__row' },
				h('div', { className: 'obc-screens__name' }, h('strong', null, (d.screens[k] && d.screens[k].title) || k), h('code', { className: 'obc-muted obc-small' }, '#/' + k),
					f[k].intro !== def(k).intro && def(k).intro && h('button', { type: 'button', className: 'obc-linkbtn obc-small', onClick: () => setK(k, { intro: def(k).intro }) }, __('Standaardtekst', 'online-basketball-coach'))),
				h('textarea', { className: 'obc-input', rows: 3, maxLength: 600, value: f[k].intro, placeholder: def(k).intro, 'aria-label': sprintf(__('Uitleg bij %s', 'online-basketball-coach'), k), onChange: (e) => setK(k, { intro: e.target.value }) }),
				h('select', { className: 'obc-input', value: f[k].guide, 'aria-label': sprintf(__('Handleiding bij %s', 'online-basketball-coach'), k), onChange: (e) => setK(k, { guide: e.target.value }) },
					h('option', { value: '' }, __('Geen handleiding', 'online-basketball-coach')),
					d.guides.map((g) => h('option', { key: g.key, value: g.key }, g.title))))))),
			h('div', null, h(Btn, { kind: 'primary', disabled: busy, onClick: submit }, busy ? __('Opslaan…', 'online-basketball-coach') : __('Schermteksten opslaan', 'online-basketball-coach'))));
	}

	function SupportForm({ ctx, from }) {
		const [f, bind, setF] = useForm({ subject: '', message: '' });
		const [sent, setSent] = useState(null);
		const [submit, busy, error] = useSubmit(() => api('/support', { method: 'POST', data: Object.assign({ route: from }, f) }), (r) => { setSent(r.notice); setF({ subject: '', message: '' }); });
		return h('div', { className: 'obc-stack', style: { maxWidth: '720px' } },
			sent && h(Alert, { tone: 'ok', onClose: () => setSent(null) }, sent),
			h(Card, { title: __('Stel een vraag', 'online-basketball-coach') },
				h('p', { className: 'obc-muted', style: { marginTop: 0 } }, sprintf(__('Je vraag gaat per e-mail naar de beheerder van Online Basketball Coach, met je naam, je e-mailadres en het scherm waar je was. Het antwoord komt op %s.', 'online-basketball-coach'), ctx.me.user.email)),
				h(FormGrid, { onSubmit: submit, busy, error, submitLabel: __('Versturen', 'online-basketball-coach') },
					h(Field, { label: __('Onderwerp', 'online-basketball-coach'), wide: true }, h('input', Object.assign({ className: 'obc-input', required: true, maxLength: 120 }, bind('subject')))),
					h(Field, { label: __('Je vraag', 'online-basketball-coach'), wide: true, hint: __('Beschrijf wat je deed en wat je zag. Zet geen gegevens van spelers in je bericht.', 'online-basketball-coach') }, h('textarea', Object.assign({ className: 'obc-input', required: true, rows: 7, maxLength: 5000 }, bind('message')))))),
			h('p', { className: 'obc-muted obc-small' }, __('Kijk ook even bij ', 'online-basketball-coach'), h('a', { href: '#/help/faq', className: 'obc-link' }, __('Veelgestelde vragen', 'online-basketball-coach')), '.'));
	}

	/* ---------- account ---------- */

	function Account({ ctx }) {
		const [s, reload, set] = useLoad(() => api('/account'), []);
		const flag = hashParts()[1] || '';
		const [notice, setNotice] = useState(flag === 'email-ok' ? __('Je nieuwe e-mailadres is bevestigd.', 'online-basketball-coach') : null);
		const [open, setOpen] = useState(null);
		const done = (r) => { if (r.notice) setNotice(r.notice); setOpen(null); if (r.name !== undefined) { set(r); ctx.reloadMe(); } };
		useEffect(() => { if (flag) window.history.replaceState(null, '', '#/account'); }, []);
		if (s.error) return h(Page, { title: __('Mijn account', 'online-basketball-coach') }, h(ErrorNote, { error: s.error }));
		if (!s.data) return h(Page, { title: __('Mijn account', 'online-basketball-coach') }, h(Loading));
		const d = s.data;
		const row = (label, value, key, btn) => h('div', { className: 'obc-acc__row' },
			h('span', { className: 'obc-acc__label' }, label),
			h('span', { className: 'obc-acc__value' }, value),
			key && h(Btn, { size: 'sm', kind: open === key ? 'ghost' : 'secondary', onClick: () => setOpen(open === key ? null : key) }, open === key ? __('Annuleren', 'online-basketball-coach') : btn));
		return h(Page, { title: __('Mijn account', 'online-basketball-coach') },
			h('div', { className: 'obc-acc' },
				notice && h(Alert, { tone: 'ok', onClose: () => setNotice(null) }, notice),
				flag === 'email-fout' && h(Alert, { tone: 'error' }, __('Deze bevestigingslink werkt niet (meer). Vraag de wijziging opnieuw aan.', 'online-basketball-coach')),
				h(Card, { title: __('Gegevens', 'online-basketball-coach') },
					row(__('Naam', 'online-basketball-coach'), d.name, 'name', __('Wijzigen', 'online-basketball-coach')),
					open === 'name' && h(NameForm, { d, onDone: done }),
					row(__('E-mailadres', 'online-basketball-coach'), h(Fragment, null, d.email, d.pending && h('span', { className: 'obc-muted obc-small', style: { display: 'block' } }, sprintf(__('Wacht op bevestiging: %s', 'online-basketball-coach'), d.pending), ' · ', h('button', { type: 'button', className: 'obc-linkbtn', onClick: () => api('/account/email', { method: 'DELETE' }).then(set) }, __('Intrekken', 'online-basketball-coach')))), 'email', __('Wijzigen', 'online-basketball-coach')),
					open === 'email' && h(EmailForm, { onDone: done }),
					row(__('Wachtwoord', 'online-basketball-coach'), '••••••••••', 'password', __('Wijzigen', 'online-basketball-coach')),
					open === 'password' && h(PasswordForm, { d, onDone: (r) => { done(r); window.setTimeout(() => window.location.reload(), 1500); } }),
					row(__('Gebruikersnaam', 'online-basketball-coach'), d.login),
					row(__('Lid sinds', 'online-basketball-coach'), fmtDate(d.registered))),
				h(Card, { title: __('Mijn coachomgeving', 'online-basketball-coach') },
					d.workspaces.length ? d.workspaces.map((w) => h('div', { key: w.id, className: 'obc-acc__row' },
						h('span', { className: 'obc-acc__label' }, w.own ? __('Eigen omgeving', 'online-basketball-coach') : (L.role[w.role] || w.role)),
						h('span', { className: 'obc-acc__value' }, h('strong', null, w.name), h('span', { className: 'obc-muted obc-small', style: { display: 'block' } },
							[plural(w.counts.teams, __('%d team', 'online-basketball-coach'), __('%d teams', 'online-basketball-coach')), plural(w.counts.trainings, __('%d training', 'online-basketball-coach'), __('%d trainingen', 'online-basketball-coach')), plural(w.counts.exercises, __('%d eigen oefening', 'online-basketball-coach'), __('%d eigen oefeningen', 'online-basketball-coach'))].join(' · '))),
						w.id !== ctx.clubId && h(Btn, { size: 'sm', onClick: () => ctx.switchClub(w.id) }, __('Openen', 'online-basketball-coach'))))
						: h('p', { className: 'obc-muted', style: { margin: 0 } }, __('Je hebt nog geen eigen coachomgeving.', 'online-basketball-coach'))),
				d.billing && d.billing.enabled && h(Card, { title: __('Abonnement', 'online-basketball-coach'), aside: h('a', { href: '#/abonnement', className: 'obc-link' }, __('Betalingen →', 'online-basketball-coach')) }, h(SubscriptionPanel, { initial: d.billing, compact: true, onChange: () => { reload(); ctx.reloadMe(); } })),
				h(Card, { title: __('Hulp', 'online-basketball-coach') },
					h('p', { style: { marginTop: 0 } }, __('Handleidingen, veelgestelde vragen en een formulier voor je vraag vind je onder Help.', 'online-basketball-coach')),
					h('span', { className: 'obc-inline' }, h('a', { href: '#/help', className: 'obc-link' }, __('Naar Help →', 'online-basketball-coach')), h('a', { href: '#/help/contact/account', className: 'obc-link' }, __('Stel een vraag', 'online-basketball-coach')))),
				d.can_delete ? h(DeleteAccount) : h(Card, { title: __('Account verwijderen', 'online-basketball-coach') }, h('p', { className: 'obc-muted', style: { margin: 0 } }, __('Je bent sitebeheerder. Een beheerdersaccount verwijder je in WordPress onder Gebruikers.', 'online-basketball-coach')))));
	}

	function NameForm({ d, onDone }) {
		const [f, bind] = useForm({ name: d.name, first_name: d.first_name, last_name: d.last_name });
		const [submit, busy, error] = useSubmit(() => api('/account', { method: 'PATCH', data: f }), onDone);
		return h('div', { className: 'obc-acc__form' }, h(FormGrid, { onSubmit: submit, busy, error },
			h(Field, { label: __('Voornaam', 'online-basketball-coach') }, h('input', Object.assign({ className: 'obc-input', maxLength: 60, autoComplete: 'given-name' }, bind('first_name')))),
			h(Field, { label: __('Achternaam', 'online-basketball-coach') }, h('input', Object.assign({ className: 'obc-input', maxLength: 60, autoComplete: 'family-name' }, bind('last_name')))),
			h(Field, { label: __('Naam in de app', 'online-basketball-coach'), wide: true, hint: __('Zo zien andere coaches je, bijvoorbeeld bij een gedeelde oefening.', 'online-basketball-coach') }, h('input', Object.assign({ className: 'obc-input', required: true, maxLength: 120 }, bind('name'))))));
	}

	function EmailForm({ onDone }) {
		const [f, bind] = useForm({ email: '', password: '' });
		const [submit, busy, error] = useSubmit(() => api('/account/email', { method: 'POST', data: f }), onDone);
		return h('div', { className: 'obc-acc__form' }, h(FormGrid, { onSubmit: submit, busy, error, submitLabel: __('Bevestigingslink sturen', 'online-basketball-coach') },
			h(Field, { label: __('Nieuw e-mailadres', 'online-basketball-coach'), hint: __('Je e-mailadres verandert pas als je op de link in de bevestigingsmail klikt.', 'online-basketball-coach') }, h('input', Object.assign({ className: 'obc-input', type: 'email', required: true, autoComplete: 'email' }, bind('email')))),
			h(Field, { label: __('Huidig wachtwoord', 'online-basketball-coach') }, h('input', Object.assign({ className: 'obc-input', type: 'password', required: true, autoComplete: 'current-password' }, bind('password'))))));
	}

	function PasswordForm({ d, onDone }) {
		const [f, bind] = useForm({ password: '', new_password: '', repeat: '' });
		const [local, setLocal] = useState(null);
		const [submit, busy, error] = useSubmit(() => {
			if (f.new_password !== f.repeat) { setLocal({ message: __('De twee nieuwe wachtwoorden zijn niet gelijk.', 'online-basketball-coach') }); return Promise.reject(null); }
			setLocal(null);
			return api('/account/password', { method: 'POST', data: { password: f.password, new_password: f.new_password } });
		}, onDone);
		return h('div', { className: 'obc-acc__form' }, h(FormGrid, { onSubmit: submit, busy, error: local || error, submitLabel: __('Wachtwoord wijzigen', 'online-basketball-coach') },
			h(Field, { label: __('Huidig wachtwoord', 'online-basketball-coach'), wide: true, hint: h('a', { href: d.reset_url, className: 'obc-link' }, __('Wachtwoord vergeten?', 'online-basketball-coach')) }, h('input', Object.assign({ className: 'obc-input', type: 'password', required: true, autoComplete: 'current-password' }, bind('password')))),
			h(Field, { label: __('Nieuw wachtwoord', 'online-basketball-coach'), hint: __('Minstens 10 tekens. Een zin van een paar woorden werkt goed.', 'online-basketball-coach') }, h('input', Object.assign({ className: 'obc-input', type: 'password', required: true, minLength: 10, autoComplete: 'new-password' }, bind('new_password')))),
			h(Field, { label: __('Nieuw wachtwoord herhalen', 'online-basketball-coach') }, h('input', Object.assign({ className: 'obc-input', type: 'password', required: true, minLength: 10, autoComplete: 'new-password' }, bind('repeat'))))));
	}

	function DeleteAccount() {
		const [open, setOpen] = useState(false);
		const [f, bind] = useForm({ password: '', confirm: '' });
		const [submit, busy, error] = useSubmit(() => api('/account/delete', { method: 'POST', data: f }), (r) => { window.location.href = r.redirect || '/'; });
		return h(Card, { title: __('Account verwijderen', 'online-basketball-coach') },
			h('p', { style: { marginTop: 0 } }, __('Je account en je coachomgeving worden definitief verwijderd: teams, trainingen, playbooks, wiki, planbord, eigen vaardigheden en bestanden. Oefeningen die je met andere coaches hebt gedeeld, blijven in de Oefeningenbank. Een lopend abonnement wordt gestopt; betaalde maanden worden niet terugbetaald. Dit kan niet ongedaan worden gemaakt.', 'online-basketball-coach')),
			!open ? h('div', null, h(Btn, { kind: 'danger', style: { borderColor: '#efc4be' }, onClick: () => setOpen(true) }, __('Account verwijderen…', 'online-basketball-coach')))
				: h(FormGrid, { onSubmit: submit, onCancel: () => setOpen(false), busy, error, submitLabel: __('Definitief verwijderen', 'online-basketball-coach') },
					h(Field, { label: __('Huidig wachtwoord', 'online-basketball-coach') }, h('input', Object.assign({ className: 'obc-input', type: 'password', required: true, autoComplete: 'current-password' }, bind('password')))),
					h(Field, { label: __('Typ VERWIJDER ter bevestiging', 'online-basketball-coach') }, h('input', Object.assign({ className: 'obc-input', required: true, autoComplete: 'off', pattern: '\\s*([Vv][Ee][Rr][Ww][Ii][Jj][Dd][Ee][Rr]|[Dd][Ee][Ll][Ee][Tt][Ee])\\s*' }, bind('confirm'))))));
	}

	/* ---------- subscription (Mollie) ---------- */

	const SUB_STATUS = { refunded: __('Terugbetaald', 'online-basketball-coach'), refund_pending: __('Wordt terugbetaald', 'online-basketball-coach'), paid: __('Betaald', 'online-basketball-coach'), open: __('Open', 'online-basketball-coach'), pending: __('In behandeling', 'online-basketball-coach'), authorized: __('Geautoriseerd', 'online-basketball-coach'), failed: __('Mislukt', 'online-basketball-coach'), expired: __('Verlopen', 'online-basketball-coach'), canceled: __('Geannuleerd', 'online-basketball-coach') };
	const CUR_SYM = { EUR: '€ ', USD: '$', GBP: '£' };
	const euro = (cents, cur) => (CUR_SYM[cur || CFG.currency] || '€ ') + (cents / 100).toLocaleString(LOCALE, { minimumFractionDigits: 2, maximumFractionDigits: 2 });

	/** Status, pay, cancel and resume; on return from Mollie it checks the payment until it is in. */
	function SubscriptionPanel({ initial, onChange, compact }) {
		const [st, setSt] = useState(initial || null);
		const [err, setErr] = useState(null);
		const [busy, setBusy] = useState(false);
		const [notice, setNotice] = useState(null);
		const [wd, setWd] = useState(false);
		const back = /abonnement\/terug/.test(window.location.hash || '');
		const [waiting, setWaiting] = useState(back);
		useEffect(() => { if (!st) api('/subscription').then(setSt, setErr); }, []);
		useEffect(() => {
			if (!back) return undefined;
			let n = 0, stop = false;
			const tick = () => api('/subscription/check', { method: 'POST' }).then((r) => {
				if (stop) return;
				setSt(r);
				if (r.active || n++ > 20) { setWaiting(false); if (r.active) { setNotice(__('Je betaling is binnen. Bedankt!', 'online-basketball-coach')); window.history.replaceState(null, '', '#/abonnement'); onChange && onChange(r); } }
				else window.setTimeout(tick, 3000);
			}, (e) => { if (!stop) { setWaiting(false); setErr(e); } });
			tick();
			return () => { stop = true; };
		}, []);
		const act = (path, confirmText, data) => {
			if (confirmText && !window.confirm(confirmText)) return;
			setBusy(true); setErr(null);
			api('/subscription/' + path, { method: 'POST', data }).then((r) => {
				setWd(false);
				if (r.checkout) { window.location.href = r.checkout; return; }
				setBusy(false); setSt(r); if (r.notice) setNotice(r.notice); onChange && onChange(r);
			}, (e) => { setBusy(false); setErr(e); });
		};
		if (!st) return err ? h(ErrorNote, { error: err }) : h(Loading);
		const until = st.paid_until ? fmtDate(st.paid_until) : '';
		const payBtn = (label) => h(Btn, { kind: 'primary', disabled: busy || !st.ready, onClick: () => act('pay') }, busy ? __('Even geduld…', 'online-basketball-coach') : label || sprintf(__('Betalen: %s per jaar', 'online-basketball-coach'), st.price));
		let body;
		if (st.exempt) body = h('p', { style: { margin: 0 } }, st.enabled ? __('Je hebt gratis toegang. Je hoeft niet te betalen.', 'online-basketball-coach') : __('Er is geen abonnement nodig.', 'online-basketball-coach'));
		else if (!st.enabled) body = h('p', { style: { margin: 0 } }, __('Er is geen abonnement nodig.', 'online-basketball-coach'));
		else if (waiting) body = h('div', { className: 'obc-sub__wait', role: 'status' }, h('span', { className: 'obc-sub__spinner', 'aria-hidden': true }), __('We wachten op de bevestiging van je betaling…', 'online-basketball-coach'));
		else if (st.active && st.status === 'active' && st.renews) body = h(Fragment, null,
			h('div', { className: 'obc-sub__state is-ok' }, h('strong', null, __('Actief', 'online-basketball-coach')), h('span', null, sprintf(__('Je abonnement wordt op %1$s automatisch verlengd voor %2$s.', 'online-basketball-coach'), until, st.price))),
			h('div', { className: 'obc-inline' }, h(Btn, { kind: 'secondary', disabled: busy, onClick: () => act('cancel', st.cancel && st.cancel.refund > 0
				? sprintf(__('Abonnement opzeggen? Je kunt de app gebruiken tot %1$s en krijgt %2$s terug voor %3$d maanden. Daarna wordt je omgeving alleen-lezen.', 'online-basketball-coach'), fmtDate(st.cancel.end), euro(st.cancel.refund), st.cancel.months)
				: sprintf(__('Abonnement opzeggen? Je kunt de app gebruiken tot %s; daarna wordt je omgeving alleen-lezen.', 'online-basketball-coach'), st.cancel ? fmtDate(st.cancel.end) : until)) }, __('Opzeggen', 'online-basketball-coach'))),
			st.cancel && st.cancel.months > 0 && h('p', { className: 'obc-muted obc-small', style: { margin: 0 } }, sprintf(__('Na het eerste jaar kun je altijd opzeggen met een maand opzegtermijn. Zeg je nu op, dan stopt het op %1$s en krijg je %2$s terug.', 'online-basketball-coach'), fmtDate(st.cancel.end), euro(st.cancel.refund))));
		else if (st.active && st.status === 'canceled') body = h(Fragment, null,
			h('div', { className: 'obc-sub__state is-warn' }, h('strong', null, __('Opgezegd', 'online-basketball-coach')), h('span', null, sprintf(__('Je kunt de app gebruiken tot %s. Daarna wordt je omgeving alleen-lezen.', 'online-basketball-coach'), until))),
			h('div', { className: 'obc-inline' }, h(Btn, { kind: 'primary', disabled: busy, onClick: () => act('resume') }, __('Toch verlengen', 'online-basketball-coach'))));
		else if (st.active) body = h(Fragment, null,
			h('div', { className: 'obc-sub__state is-ok' }, h('strong', null, __('Actief', 'online-basketball-coach')), h('span', null, st.status === 'past_due' ? __('De automatische verlenging is niet gelukt. Betaal om door te gaan.', 'online-basketball-coach') : sprintf(__('Betaald tot %s. Je abonnement wordt niet automatisch verlengd.', 'online-basketball-coach'), until))),
			st.status === 'past_due' && h('div', null, payBtn(__('Nu betalen', 'online-basketball-coach'))));
		else body = h(Fragment, null,
			st.status === 'withdrawn' ? h('div', { className: 'obc-sub__state is-warn' }, h('strong', null, __('Herroepen', 'online-basketball-coach')), h('span', null, __('Je hebt je abonnement herroepen. Je kunt alles bekijken, maar niets wijzigen. Sluit opnieuw een abonnement af om verder te gaan.', 'online-basketball-coach')))
				: st.paid_until && h('div', { className: 'obc-sub__state is-err' }, h('strong', null, __('Verlopen', 'online-basketball-coach')), h('span', null, sprintf(__('Je abonnement liep tot %s. Je kunt alles bekijken, maar niets wijzigen.', 'online-basketball-coach'), until))),
			h('div', { className: 'obc-sub__offer' },
				h('div', { className: 'obc-sub__price' }, h('strong', null, st.price), h('span', null, __('per jaar, inclusief btw', 'online-basketball-coach'))),
				h('ul', { className: 'obc-sub__list' }, [__('Opleidingsplan, planbord en vaardighedenbank', 'online-basketball-coach'), __('Oefeningenbank met tekentool en sjablonen', 'online-basketball-coach'), __('Trainingen voorbereiden en in de zaal gebruiken', 'online-basketball-coach'), __('Playbooks om met je team te delen', 'online-basketball-coach')].map((x, i) => h('li', { key: i }, x))),
				payBtn(),
				h('p', { className: 'obc-muted obc-small', style: { margin: 0 } }, __('Je betaalt direct via Mollie met iDEAL, creditcard of Bancontact. Het abonnement loopt door tot je opzegt; opzeggen kan altijd in Mijn account. Binnen 14 dagen kun je herroepen.', 'online-basketball-coach')),
				st.terms_url && h('a', { href: st.terms_url, target: '_blank', rel: 'noopener', className: 'obc-link obc-small' }, __('Voorwaarden', 'online-basketball-coach')),
				!st.ready && h(Alert, { tone: 'warn' }, __('Betalen is nog niet ingesteld. Neem contact op met de beheerder van de site.', 'online-basketball-coach'))));
		const withdraw = st.withdraw && !waiting && h('div', { className: 'obc-sub__withdraw' },
			h('strong', null, __('Herroepen binnen de bedenktijd', 'online-basketball-coach')),
			h('span', null, sprintf(__('Tot en met %s kun je je abonnement zonder opgave van reden herroepen. Je betaalt alleen voor de dagen dat je de app kon gebruiken.', 'online-basketball-coach'), fmtDate(st.withdraw.until))),
			!wd ? h('div', null, h(Btn, { onClick: () => setWd(true) }, __('Abonnement herroepen', 'online-basketball-coach')))
				: h('div', { className: 'obc-sub__confirm', role: 'group', 'aria-label': __('Herroeping bevestigen', 'online-basketball-coach') },
					h('p', { style: { margin: 0 } }, sprintf(__('Je hebt de app %1$s kunnen gebruiken. Daarvoor betaal je %2$s; je krijgt %3$s terug. Je omgeving wordt direct alleen-lezen.', 'online-basketball-coach'), plural(st.withdraw.days, __('%d dag', 'online-basketball-coach'), __('%d dagen', 'online-basketball-coach')), euro(st.withdraw.keep), euro(st.withdraw.refund))),
					h('div', { className: 'obc-inline' },
						h(Btn, { kind: 'danger', disabled: busy, onClick: () => act('withdraw', null, { confirm: true }) }, busy ? __('Bezig…', 'online-basketball-coach') : __('Herroeping bevestigen', 'online-basketball-coach')),
						h(Btn, { kind: 'ghost', onClick: () => setWd(false) }, __('Niet herroepen', 'online-basketball-coach')))));
		const pays = (st.payments || []).filter((p) => p.status !== 'open' || p === st.payments[0]);
		return h('div', { className: 'obc-sub' },
			st.test && h(Badge, { tone: 'warn' }, __('Testmodus: er wordt niet echt betaald', 'online-basketball-coach')),
			notice && h(Alert, { tone: 'ok', onClose: () => setNotice(null) }, notice),
			h(ErrorNote, { error: err, onClose: () => setErr(null) }),
			body,
			withdraw,
			!compact && pays.length > 0 && h('div', { className: 'obc-sub__pays' },
				h('h3', { className: 'obc-dialog__label' }, __('Betalingen', 'online-basketball-coach')),
				h('table', { className: 'obc-sub__table' }, h('tbody', null, pays.map((p) => h('tr', { key: p.id },
					h('td', null, fmtDate((p.paid_at || p.created || '').slice(0, 10))),
					h('td', null, p.kind === 'renewal' ? __('Verlenging', 'online-basketball-coach') : p.kind === 'refund' ? __('Terugbetaling', 'online-basketball-coach') : __('Eerste jaar', 'online-basketball-coach')),
					h('td', null, (p.amount < 0 ? '− ' : '') + euro(Math.abs(p.amount || 0), p.currency)),
					h('td', null, h(Badge, { tone: p.status === 'paid' || p.status === 'refunded' ? 'ok' : ['failed', 'expired', 'canceled'].indexOf(p.status) >= 0 ? 'error' : 'neutral' }, SUB_STATUS[p.status] || p.status))))))));
	}

	/** A new coach without a paid year: pay first, then the workspace is made. */
	function SubscribeGate({ me, onPaid }) {
		return h('div', { className: 'obc-standalone obc-subgate' },
			h('div', { className: 'obc-subgate__box' },
				h('span', { className: 'obc-brand__mark', style: { display: 'inline-flex' } }, IconBall(40)),
				h('h1', { className: 'obc-subgate__title' }, sprintf(__('Welkom, %s', 'online-basketball-coach'), (me.user.name || '').split(' ')[0])),
				h('p', { className: 'obc-muted', style: { margin: 0 } }, __('Sluit je jaarabonnement af om je coachomgeving te maken.', 'online-basketball-coach')),
				h(SubscriptionPanel, { initial: null, compact: true, onChange: (r) => { if (r.active) onPaid(); } }),
				CFG.logoutUrl && h('a', { href: CFG.logoutUrl, className: 'obc-link obc-small' }, __('Uitloggen', 'online-basketball-coach'))));
	}

	function SubscriptionPage({ ctx }) {
		return h(Page, { title: __('Abonnement', 'online-basketball-coach') }, h('div', { style: { maxWidth: '760px' } }, h(Card, null, h(SubscriptionPanel, { initial: null, onChange: () => ctx.reloadMe() }))));
	}

	/* ---------- shell ---------- */

	function App() {
		const route = useRoute();
		const [me, setMe] = useState(null);
		const [err, setErr] = useState(null);
		const [clubId, setClubId] = useState(null);
		const [seasons, setSeasons] = useState([]);
		const [seasonId, setSeasonId] = useState(null);
		const [navOpen, setNavOpen] = useState(false);

		const pickClub = (m, prefer) => {
			const c = m.clubs.find((x) => x.id === prefer) || m.clubs.find((x) => x.id === (m.current_club || CFG.currentClub)) || m.clubs[0];
			setClubId(c ? c.id : null);
		};
		const reloadMe = useCallback(() => api('/me').then(setMe, () => null), []);
		useEffect(() => { api('/me').then((m) => { setMe(m); pickClub(m); }, setErr); }, []);

		const loadSeasons = useCallback(() => {
			if (!clubId) return Promise.resolve();
			return api('/clubs/' + clubId + '/seasons').then((r) => {
				setSeasons(r.items);
				const active = r.items.find((s) => s.status === 'active') || r.items[0];
				setSeasonId((cur) => (r.items.some((s) => s.id === cur) ? cur : active ? active.id : null));
			}, setErr);
		}, [clubId]);
		useEffect(() => { loadSeasons(); }, [loadSeasons]);

		if (err) return h('div', { className: 'obc-standalone' }, h(ErrorNote, { error: err }));
		if (!me) return h('div', { className: 'obc-standalone' }, h(Loading));
		const club = me.clubs.find((c) => c.id === clubId);
		const bill = me.billing || {};
		if (bill.required && !bill.active && !me.clubs.some((c) => c.kind !== 'central')) return h(SubscribeGate, { me, onPaid: () => api('/me').then((m) => { setMe(m); go('nieuw'); }) });
		if (!club || route.name === 'nieuw') return h(Onboarding, { me, onDone: (m) => { setMe(m); pickClub(m, m.created); go('start'); } });
		TZ = club.timezone || TZ;

		const can = (cap) => club.caps.indexOf(cap) >= 0;
		const season = seasons.find((s) => s.id === seasonId) || null;
		const ctx = { club, clubId, can, seasons, seasonId, season, rules: null, setSeasonId, reloadSeasons: loadSeasons, base: '/clubs/' + clubId, me, setMe, reloadMe };
		const switchClub = (id) => {
			setClubId(id); setSeasonId(null); setSeasons([]);
			api('/me/club', { method: 'POST', data: { club_id: id } }).catch(() => {});
			go('dashboard');
		};
		ctx.switchClub = switchClub;

		const navGroups = menuGroups(club, can).map(([title, items]) => [title, items.filter((n) => n[2])]).filter((g) => g[1].length);
		const nav = [].concat(...navGroups.map((g) => g[1]));
		NAV.labels = Object.assign({ help: __('Help', 'online-basketball-coach') }, ...nav.map((n) => ({ [n[0]]: n[1] })));
		const extra = ['account', 'help', 'abonnement'].indexOf(route.name) >= 0;
		const name = extra || nav.some((n) => n[0] === route.name) ? route.name : nav[0][0];
		const showSeason = ['teams', 'trainingen', 'playbook'].indexOf(name) >= 0 && !route.id;

		let screen;
		if (route.name === 'start' && can('document.write')) screen = h(SetupWizard, { ctx });
		else if (name === 'opleidingsplan') screen = h(Plan, { ctx });
		else if (name === 'planbord') screen = h(SeasonPlan, { ctx });
		else if (name === 'vaardigheden') screen = h(Skills, { ctx });
		else if (name === 'leerlijn') screen = h(Leerlijn, { ctx });
		else if (name === 'leerlijnbeheer') screen = CFG.lrnAdmin ? h(LeerlijnBeheer) : h(Page, { title: __('Leerlijn beheren', 'online-basketball-coach') }, h(Empty, null, __('Alleen voor de redactie.', 'online-basketball-coach')));
		else if (name === 'videos') screen = h(VideoWall, { ctx, openId: route.id || null });
		else if (name === 'oefeningen') screen = h(Exercises, { key: 'ex' + (route.id || ''), ctx, openId: route.id ? Number(route.id) : null });
		else if (name === 'trainingen') screen = route.id ? h(TrainingDetail, { key: route.id, ctx, id: route.id, sub: route.sub }) : h(Trainings, { ctx });
		else if (name === 'playbook') screen = h(Playbook, { ctx });
		else if (name === 'wiki') screen = h(Wiki, { ctx, id: route.id ? Number(route.id) : null });
		else if (name === 'teams') screen = h(TeamsScreen, { ctx });
		else if (name === 'beheer') screen = h(AdminScreen, { ctx });
		else if (name === 'account') screen = h(Account, { ctx });
		else if (name === 'abonnement') screen = h(SubscriptionPage, { ctx });
		else if (name === 'help') screen = h(Help, { ctx });
		else screen = h(Dashboard, { ctx });

		return h('div', { className: cx('obc-shell', navOpen && 'is-nav-open') },
			h('aside', { className: 'obc-side' },
				h('a', { className: 'obc-brand', href: '#/dashboard' },
					(CFG.logoDark || CFG.logo) ? h('span', { className: cx('obc-brand__logo is-site', !CFG.logoDark && 'has-bg') }, h('img', { src: CFG.logoDark || CFG.logo, alt: CFG.brand || '' })) : h('span', { className: 'obc-brand__mark' }, IconBall(34)),
					!(CFG.logoDark || CFG.logo) && h('span', { className: 'obc-brand__name' }, CFG.brand || 'Online Basketball Coach')),
				h('nav', { className: 'obc-nav', 'aria-label': __('Hoofdmenu', 'online-basketball-coach') },
					navGroups.map(([title, items], gi) => h('div', { key: gi, className: 'obc-nav__group', role: title ? 'group' : undefined, 'aria-labelledby': title ? 'obc-nav-g' + gi : undefined },
						title && h('span', { className: 'obc-nav__title', id: 'obc-nav-g' + gi }, title),
						items.map(([k, label]) => h('a', { key: k, href: '#/' + k, className: cx('obc-nav__item', name === k && 'is-active'), 'aria-current': name === k ? 'page' : undefined, onClick: () => setNavOpen(false) }, label))))),
				h('div', { className: 'obc-side__foot' },
					club.kind !== 'central' && CFG.tcPortaal && h('a', { href: TC_PORTAAL, className: 'obc-side__logout', target: '_blank', rel: 'noopener' }, __('Coach je bij een club? TC Portaal', 'online-basketball-coach')),
					CFG.logoutUrl && h('a', { href: CFG.logoutUrl, className: 'obc-side__logout' }, __('Uitloggen', 'online-basketball-coach')))),
			h('div', { className: 'obc-main' },
				h('div', { className: 'obc-top' },
					h('button', { type: 'button', className: 'obc-top__menu', onClick: () => setNavOpen(!navOpen), 'aria-expanded': navOpen }, __('Menu', 'online-basketball-coach')),
					me.clubs.length > 1
						? h('select', { className: 'obc-input obc-top__club', value: clubId, onChange: (e) => switchClub(parseInt(e.target.value, 10)), 'aria-label': __('Coachomgeving', 'online-basketball-coach') }, byName(me.clubs).map((c) => h('option', { key: c.id, value: c.id }, c.name)))
						: h('span', { className: 'obc-top__clubname' }, club.name),
					showSeason && seasons.length > 0 && h('label', { className: 'obc-top__season' },
						h('span', { className: 'obc-muted' }, __('Seizoen', 'online-basketball-coach')),
						h('select', { className: 'obc-input obc-input--sm', value: seasonId || '', onChange: (e) => setSeasonId(parseInt(e.target.value, 10)) },
							seasons.map((s) => h('option', { key: s.id, value: s.id }, s.name + (s.status !== 'active' ? ' · ' + L.season[s.status] : ''))))),
					h('span', { className: 'obc-top__spacer' }),
					h(HelpButton, { screen: route.name === 'start' ? 'start' : name }),
					h('a', { href: '#/account', className: 'obc-top__me', title: __('Mijn account', 'online-basketball-coach'), 'aria-label': __('Mijn account', 'online-basketball-coach') }, initials(me.user.name))),
				bill.required && !bill.active && club.kind !== 'central' && name !== 'abonnement' && h('div', { className: 'obc-subbar', role: 'status' },
					h('span', null, h('strong', null, bill.paid_until ? __('Je abonnement is verlopen.', 'online-basketball-coach') : __('Je hebt nog geen abonnement.', 'online-basketball-coach')), ' ', __('Je kunt alles bekijken, maar niets wijzigen.', 'online-basketball-coach')),
					h('a', { href: '#/abonnement', className: 'obc-btn obc-btn--primary obc-btn--sm' }, sprintf(__('Betalen (%s per jaar)', 'online-basketball-coach'), bill.price))),
				bill.required && bill.active && bill.status === 'past_due' && name !== 'abonnement' && h('div', { className: 'obc-subbar is-warn', role: 'status' },
					h('span', null, h('strong', null, __('De verlenging van je abonnement is niet gelukt.', 'online-basketball-coach')), ' ', __('Betaal binnenkort om door te kunnen gaan.', 'online-basketball-coach')),
					h('a', { href: '#/abonnement', className: 'obc-btn obc-btn--primary obc-btn--sm' }, __('Nu betalen', 'online-basketball-coach'))),
				h('main', { className: 'obc-content', key: clubId }, screen)));
	}


	/* ---------------- mount ---------------- */

	function mount(el) {
		el.setAttribute('data-mounted', '1');
		if (wp.element.createRoot) {
			const root = wp.element.createRoot(el);
			root.render(h(App));
			return root;
		}
		wp.element.render(h(App), el);
		return { unmount: () => wp.element.unmountComponentAtNode && wp.element.unmountComponentAtNode(el) };
	}

	window.OBCApp = { mount };
	const auto = () => {
		const el = document.getElementById('obc-app');
		if (el && !el.getAttribute('data-mounted')) mount(el);
	};
	if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', auto);
	else auto();
})();
