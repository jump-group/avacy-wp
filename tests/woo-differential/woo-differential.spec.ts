import { test, expect, Page, BrowserContext, APIRequestContext } from '@playwright/test';
import * as fs from 'fs';

/**
 * Banco differenziale: gli stessi ordini su due versioni del plugin WP Avacy (DIFF_VERSION = old | new).
 * Ogni scenario registra le righe che arrivano all'archivio finto; compare.mjs confronta le versioni.
 * `expectNew`: righe attese con la versione nuova; `exception`: perche' la versione nuova puo' non registrare.
 * Dati inventati. La coda del cron (riserva e nuovi tentativi) si esegue a mano con /avacy-diff/queue/.
 */

const VERSION = process.env.DIFF_VERSION ?? 'new';
const WC = process.env.DIFF_WC ?? '';
const OUT = process.env.DIFF_OUT ?? 'risultati.json';
const TYPE = 'woocommerce_checkout_form';
const results: any[] = [];

type Opts = { newsletter?: boolean; terms?: boolean; payment?: string; switchOn?: boolean; choices?: Record<string, string>; checkoutPath?: string; steps?: boolean; ticks?: Record<string, boolean> };

async function json(request: APIRequestContext, path: string, data?: unknown) {
  const res = data === undefined ? await request.get(path) : await request.post(path, { data });
  const text = await res.text();
  try { return JSON.parse(text); } catch { throw new Error(`${path}: ${res.status()} ${text.slice(0, 300)}`); }
}

// archivio vuoto, form configurato: newsletter sulla casella facoltativa, Termini sulla casella dei Termini
async function prepare(request: APIRequestContext, opts: Opts = {}) {
  await json(request, '/avacy-test-api/reset', {});
  await json(request, '/avacy-test-woo-order/?set=reset');
  const choices = { newsletter: 'field:billing_privacy', terms_and_conditions: 'field:terms', ...(opts.choices ?? {}) };
  const features: Record<string, string> = {};
  for (const [k, v] of Object.entries(choices)) features[`avacy_${TYPE}__consent_feature_${k}`] = v;
  await json(request, '/avacy-test-api/set', {
    avacy_tenant: 'test-harness', avacy_webspace_id: '11111111-1111-1111-1111-111111111111', avacy_api_token: 'test-token',
    avacy_enable_preemptive_block: 'off', [`avacy_${TYPE}__radio_enabled`]: opts.switchOn === false ? 'off' : 'on',
    avacy_form_field_wc_email: 'on', avacy_form_field_wc_first_name: 'on', ...features,
  });
}

async function setSwitch(request: APIRequestContext, on: boolean) {
  await json(request, '/avacy-test-api/set', { [`avacy_${TYPE}__radio_enabled`]: on ? 'on' : 'off' });
}

async function guest(ctx: BrowserContext, base: string) {
  await ctx.addCookies([{ name: 'avacy_test_guest', value: '1', url: base }]);
}

const VALUES: Record<string, string> = { first_name: 'Ginevra', last_name: 'Fittizia', address_1: 'Via Immaginaria 7', city: 'Roma', postcode: '00199', phone: '3000000001' };

// compila i campi a video con valori inventati (anche i layout di Fluid Checkout e CartFlows)
async function fillVisible(page: Page, email: string) {
  for (const el of await page.$$('form.checkout input:not([type=hidden]):not([type=checkbox]):not([type=radio]):not([type=submit])')) {
    const n = (await el.getAttribute('name')) || '';
    if (!n || /coupon|password/.test(n) || !(await el.isVisible()) || !(await el.isEditable())) continue;
    const key = Object.keys(VALUES).find((k) => n.endsWith(k));
    await el.fill(/email/.test(n) ? email : key ? VALUES[key] : 'Valore inventato').catch(() => {});
  }
  for (const sel of await page.$$('form.checkout select')) {
    const n = (await sel.getAttribute('name')) || '';
    if (/country$/.test(n) && (await sel.isVisible())) await sel.selectOption('IT').catch(() => {});
  }
  await page.waitForTimeout(500);
  for (const sel of await page.$$('form.checkout select')) {
    const n = (await sel.getAttribute('name')) || '';
    if (/state$/.test(n) && (await sel.isVisible())) await sel.selectOption('RM').catch(() => {});
  }
}

// il metodo di pagamento: WooCommerce ridisegna la zona dopo ogni ricalcolo, si aspetta che finisca
async function pay(page: Page, method: string) {
  await page.waitForFunction(() => !document.querySelector('.blockUI'), null, { timeout: 30_000 }).catch(() => {});
  await page.evaluate((m) => {
    const el = document.querySelector(`#payment_method_${m}`) as HTMLInputElement | null;
    if (el) { el.checked = true; el.dispatchEvent(new Event('change', { bubbles: true })); el.dispatchEvent(new Event('click', { bubbles: true })); }
  }, method);
  await expect(page.locator(`#payment_method_${method}`)).toBeChecked();
}

// il clic senza aprire la pagina di ringraziamento: si aspetta che la navigazione sia davvero fermata
async function clickWithoutThankYou(page: Page, request: APIRequestContext, email: string, opts: Opts = {}) {
  let stopped!: () => void;
  const done = new Promise<void>((r) => (stopped = r));
  await page.route(/order-received/, (route) => { stopped(); return route.abort(); });
  await classic(page, request, email, opts, null);
  await done;
  await page.unroute(/order-received/);
}

async function product(request: APIRequestContext): Promise<number> {
  return (await json(request, '/avacy-test-woo-info/')).product;
}

// checkout classico fino al clic su «Effettua ordine»; ritorna dopo la pagina di ringraziamento (o dove si ferma)
async function classic(page: Page, request: APIRequestContext, email: string, opts: Opts = {}, waitFor: RegExp | null = /order-received/) {
  await page.goto(`/?add-to-cart=${await product(request)}`);
  await page.goto(opts.checkoutPath ?? '/checkout/');
  await page.waitForSelector('form.checkout', { timeout: 60_000 });
  await page.waitForTimeout(1000);
  await fillVisible(page, email);
  const ticks: Record<string, boolean> = { '#billing_privacy': opts.newsletter ?? true, ...(opts.ticks ?? {}) };
  for (let i = 0; opts.steps && i < 5; i++) {
    for (const [sel, on] of Object.entries(ticks)) {
      if (await page.locator(sel).first().isVisible().catch(() => false)) await page.setChecked(sel, on).catch(() => {});
    }
    const next = page.locator('.fc-step__next-step:visible').first();
    if (!(await next.count())) break;
    await next.click().catch(() => {});
    await page.waitForTimeout(2500);
    await fillVisible(page, email);
  }
  // contanti alla consegna se lo scenario non sceglie: il metodo proposto da WooCommerce cambia tra le versioni
  await pay(page, opts.payment ?? 'cod');
  await page.waitForFunction(() => !document.querySelector('form.checkout .blockUI'), null, { timeout: 30_000 }).catch(() => {});
  await page.waitForTimeout(1500);
  for (const [sel, on] of Object.entries(ticks)) await page.setChecked(sel, on, { timeout: 5000 }).catch(() => {});
  if (opts.terms !== false) await page.setChecked('#terms', true, { timeout: 5000 }).catch(() => {});
  await pay(page, opts.payment ?? 'cod');
  await page.click('#place_order');
  if (waitFor) await page.waitForURL(waitFor, { timeout: 60_000 });
}

// un ordine dalla Store API (checkout a blocchi, pagamenti rapidi); ritorna id e indirizzo della pagina dopo il pagamento
async function storeApi(page: Page, request: APIRequestContext, email: string, o: { payment?: string; express?: boolean; field?: boolean } = {}) {
  await page.goto(`/?add-to-cart=${await product(request)}`);
  const res = await page.evaluate(async ({ payment, express, field, email }) => {
    const cart = await fetch('/?rest_route=/wc/store/v1/cart', { credentials: 'same-origin' });
    const nonce = cart.headers.get('Nonce') || cart.headers.get('X-WC-Store-API-Nonce') || '';
    const addr = { first_name: 'Ginevra', last_name: 'Fittizia', address_1: 'Via Immaginaria 7', city: 'Roma', postcode: '00199', country: 'IT', state: 'RM', phone: '3000000001' };
    const body: any = { billing_address: { ...addr, email }, shipping_address: addr, payment_method: payment, payment_data: express ? [{ key: 'express_payment_type', value: 'apple_pay' }] : [] };
    if (field) body.additional_fields = { 'avacy-diff/newsletter': true };
    const r = await fetch('/?rest_route=/wc/store/v1/checkout', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', Nonce: nonce, 'X-WC-Store-API-Nonce': nonce }, body: JSON.stringify(body) });
    return { status: r.status, body: await r.json() };
  }, { payment: o.payment ?? 'cod', express: !!o.express, field: !!o.field, email });
  if (!res.body.order_id) throw new Error('Store API: ' + JSON.stringify(res).slice(0, 400));
  return { id: res.body.order_id as number, redirect: res.body.payment_result?.redirect_url as string };
}

// riserva e nuovi tentativi: la coda gira come dal cron; poi si aspetta che il registro resti fermo
async function settle(request: APIRequestContext) {
  for (let i = 0; i < 2; i++) await json(request, '/avacy-diff/queue/');
  let last = -1;
  for (let i = 0; i < 8; i++) {
    const n = (await json(request, '/avacy-test-api/state')).consentLog.length;
    if (n === last) break;
    last = n;
    await new Promise((r) => setTimeout(r, 500));
  }
}

function kind(html: string): string {
  if (html.includes('order-confirmation')) return 'riserva';
  if (html.includes('avacy-woocommerce-consent')) return 'clic';
  if (html.includes('woocommerce-checkout')) return '1.5.x';
  return 'altro';
}

async function record(request: APIRequestContext, id: string, title: string, expectNew: number, exception: string | null, orderIds: number[], extra: Record<string, unknown> = {}) {
  await settle(request);
  const state = await json(request, '/avacy-test-api/state');
  const rows = state.consentLog.map((e: any) => {
    const b = e.body ?? {};
    const html = typeof b.html_form === 'string' ? (() => { try { return JSON.parse(b.html_form); } catch { return b.html_form; } })() : '';
    return {
      kind: kind(String(html)), optin: b.optin, consent_features: b.consent_features, features_shown: b.features_shown ?? null,
      uuid: b.uuid ?? null, identifier: b.identifier, ip: b.ip_address, consent_data: b.consent_data,
      html_len: String(html).length, html_has_personal: /Ginevra|Fittizia|Immaginaria|3000000001|@example\.test/.test(String(html)),
      html_attrs: (String(html).match(/data-avacy-[a-z-]+="[^"]*"/g) ?? []).filter((a) => !a.includes('time=')),
    };
  });
  const orders = [];
  for (const oid of orderIds) {
    const o = await json(request, `/avacy-diff/order/?id=${oid}`);
    orders.push({ id: o.id, status: o.status, created_via: o.created_via, created_gmt: o.created_gmt, meta: Object.keys(o.meta ?? {}), fallback: o.meta?._avacy_consent_fallback?.status ?? null, notes: (o.notes ?? []).filter((n: string) => n.includes('Avacy')) });
  }
  results.push({ id, title, expectNew, exception, rows, orders, phpErrors: state.phpErrors, ...extra });
}

async function lastOrderId(request: APIRequestContext): Promise<number> {
  return (await json(request, '/avacy-diff/order/')).id;
}

// in volo: l'ordine nasce con la 1.5.2 (cartella avacy-alt nel giro della versione nuova), poi l'aggiornamento
async function toOld(request: APIRequestContext) {
  if (VERSION === 'new') await json(request, '/avacy-diff/switch/?to=alt&forget_since=1');
}
async function toNew(request: APIRequestContext) {
  if (VERSION === 'new') await json(request, '/avacy-diff/switch/?to=main');
}

let n = 0;
const mail = () => `cliente.${VERSION}.${Date.now()}.${++n}@example.test`;

test.describe(`differenziale ${VERSION} su WooCommerce ${WC}`, () => {
  let ctx: BrowserContext;
  let page: Page;
  let admin: Page;
  test.beforeAll(async ({ browser, baseURL }) => {
    ctx = await browser.newContext({ baseURL });
    await guest(ctx, baseURL!);
    page = await ctx.newPage();
    admin = await (await browser.newContext({ baseURL })).newPage();
  });
  test.afterEach(async ({ request }, info) => {
    // uno scenario fallito resta nei risultati: il confronto lo segnala come non verificato
    if (info.status !== 'passed' && info.status !== 'skipped') {
      const id = info.title.split(' ')[0];
      if (!results.some((r) => r.id === id)) results.push({ id, title: info.title, failed: true, error: String(info.error?.message ?? '').slice(0, 400), rows: [] });
    }
    await json(request, '/avacy-diff/switch/?to=main').catch(() => {});
    // salvato dopo ogni scenario: un worker che riparte dopo un errore non perde i risultati di prima
    const before = fs.existsSync(OUT) ? JSON.parse(fs.readFileSync(OUT, 'utf8')).results : [];
    const merged = [...before.filter((r: any) => !results.some((x) => x.id === r.id)), ...results];
    fs.writeFileSync(OUT, JSON.stringify({ version: VERSION, wc: WC, results: merged }, null, 1));
  });

  // --- checkout classico ---
  for (const [id, payment, title] of [['C1', 'cod', 'classico, contanti alla consegna'], ['C2', 'bacs', 'classico, bonifico'], ['C3', 'cheque', 'classico, assegno']] as const) {
    test(`${id} ${title}`, async ({ request }) => {
      await prepare(request);
      await classic(page, request, mail(), { payment });
      await record(request, id, title, 1, null, [await lastOrderId(request)]);
    });
  }
  test('C4 classico, pagina di pagamento esterna e ritorno', async ({ request }) => {
    await prepare(request);
    await classic(page, request, mail(), { payment: 'avacy_redirect' }, /external-pay/);
    await page.click('#avacy-pay');
    await page.waitForURL(/order-received/);
    await record(request, 'C4', 'classico, pagina di pagamento esterna e ritorno', 1, null, [await lastOrderId(request)]);
  });
  test('C5 classico, pagina di pagamento esterna chiusa senza tornare', async ({ request }) => {
    await prepare(request);
    await classic(page, request, mail(), { payment: 'avacy_redirect' }, /external-pay/);
    await record(request, 'C5', 'classico, pagina esterna chiusa', 1, null, [await lastOrderId(request)]);
  });
  test('C6 classico, pagamento fallito (ordine «fallito») e poi pagato da «Paga l\'ordine»', async ({ request }) => {
    await prepare(request);
    await classic(page, request, mail(), { payment: 'avacy_failed' });
    const id = await lastOrderId(request);
    const o = await json(request, `/avacy-diff/order/?id=${id}`);
    await page.goto(o.pay_url);
    await pay(page, 'cod');
    await page.setChecked('#terms', true).catch(() => {});
    await page.click('#place_order');
    await page.waitForURL(/order-received/);
    await record(request, 'C6', 'classico, fallito e poi pagato', 1, null, [id]);
  });
  test('C7 classico, pagamento rifiutato sul checkout e riprovato', async ({ request }) => {
    await prepare(request);
    await classic(page, request, mail(), { payment: 'avacy_fail' }, null);
    await expect(page.getByRole('alert').filter({ hasText: 'Pagamento di prova rifiutato' })).toBeVisible({ timeout: 30_000 });
    await pay(page, 'cod');
    await page.click('#place_order');
    await page.waitForURL(/order-received/);
    await record(request, 'C7', 'classico, rifiutato e riprovato', 1, null, [await lastOrderId(request)]);
  });
  test('C8 classico, pagina di ringraziamento ricaricata due volte', async ({ request }) => {
    await prepare(request);
    await classic(page, request, mail());
    await page.reload();
    await page.reload();
    await record(request, 'C8', 'classico, due ricariche', 1, null, [await lastOrderId(request)]);
  });
  test('C9 classico, interruttore Save spento', async ({ request }) => {
    await prepare(request, { switchOn: false });
    await classic(page, request, mail());
    await record(request, 'C9', 'classico, Save spento', 0, null, [await lastOrderId(request)]);
  });
  test('C10 classico, Save spento al clic e acceso prima della pagina di ringraziamento', async ({ request }) => {
    await prepare(request, { switchOn: false });
    await clickWithoutThankYou(page, request, mail());
    const id = await lastOrderId(request);
    await setSwitch(request, true);
    await page.goto((await json(request, `/avacy-diff/order/?id=${id}`)).received_url);
    await record(request, 'C10', 'classico, Save acceso dopo il clic', 1, null, [id]);
  });

  // --- pagamenti rapidi ---
  test('E1 pagamento rapido simulato che passa dal modulo classico (fuori dal canale)', async ({ request }) => {
    await prepare(request);
    await page.goto(`/?add-to-cart=${await product(request)}`);
    await page.goto('/checkout/');
    await fillVisible(page, mail());
    await page.setChecked('#billing_privacy', true);
    await pay(page, 'cod');
    await page.setChecked('#terms', true).catch(() => {});
    const res = await page.evaluate(async () => {
      const form = document.querySelector('form.checkout') as HTMLFormElement;
      const r = await fetch('/?wc-ajax=avacy_test_express', { method: 'POST', body: new URLSearchParams(new FormData(form) as any) });
      return r.json();
    });
    expect(res.result).toBe('success');
    await page.goto(res.redirect);
    await record(request, 'E1', 'rapido dal modulo classico', 1, null, [await lastOrderId(request)]);
  });
  test('E2 pagamento rapido simulato dalla Store API (segno express)', async ({ request }) => {
    await prepare(request);
    const o = await storeApi(page, request, mail(), { express: true });
    await page.goto(o.redirect);
    await record(request, 'E2', 'rapido dalla Store API', 1, null, [o.id]);
  });

  // --- checkout a blocchi (Store API) ---
  test('B1 blocchi (Store API) senza casella aggiuntiva', async ({ request }) => {
    await prepare(request);
    const o = await storeApi(page, request, mail());
    await page.goto(o.redirect);
    await record(request, 'B1', 'blocchi senza casella', 1, null, [o.id]);
  });
  test('B2 blocchi (Store API) con casella aggiuntiva spuntata', async ({ request }) => {
    test.skip(WC.startsWith('8.'), 'campi aggiuntivi dei blocchi: WooCommerce 8.9 e successive');
    await prepare(request);
    await json(request, '/avacy-diff/set/', { avacy_diff_blocks_field: 'on' });
    try {
      const o = await storeApi(page, request, mail(), { field: true });
      await page.goto(o.redirect);
      await record(request, 'B2', 'blocchi con casella aggiuntiva', 1, null, [o.id]);
    } finally {
      await json(request, '/avacy-diff/set/', { avacy_diff_blocks_field: null });
    }
  });
  test('B3 blocchi, pagina di ringraziamento ricaricata due volte', async ({ request }) => {
    await prepare(request);
    const o = await storeApi(page, request, mail());
    await page.goto(o.redirect);
    await page.reload();
    await page.reload();
    await record(request, 'B3', 'blocchi, due ricariche', 1, null, [o.id]);
  });
  test('B4 blocchi, pagamento fallito e poi pagato da «Paga l\'ordine»', async ({ request }) => {
    await prepare(request);
    const o = await storeApi(page, request, mail(), { payment: 'avacy_failed' });
    await page.goto(o.redirect);
    // la coda gira prima del pagamento: un ordine fallito non deve mai registrare (anche se poi non viene pagato)
    await settle(request);
    const atFailed = (await json(request, '/avacy-test-api/state')).consentLog.length;
    await page.goto((await json(request, `/avacy-diff/order/?id=${o.id}`)).pay_url);
    await pay(page, 'cod');
    await page.setChecked('#terms', true).catch(() => {});
    await page.click('#place_order');
    await page.waitForURL(/order-received/);
    await record(request, 'B4', 'blocchi, fallito e poi pagato', 1, null, [o.id], { rowsAtFailedPage: atFailed });
  });
  test('B5 blocchi, pagina vista prima dal personale del negozio e poi dal cliente', async ({ request }) => {
    await prepare(request);
    const o = await storeApi(page, request, mail());
    await admin.goto(o.redirect);
    await settle(request);
    const byStaff = (await json(request, '/avacy-test-api/state')).consentLog.length;
    await page.goto(o.redirect);
    await record(request, 'B5', 'blocchi, personale e poi cliente', 1, null, [o.id], { rowsAfterStaff: byStaff });
  });
  test('B6 blocchi, pagina di ringraziamento aperta dopo piu\' di 24 ore', async ({ request }) => {
    await prepare(request);
    const o = await storeApi(page, request, mail());
    await json(request, `/avacy-diff/age/?id=${o.id}&hours=25`);
    await page.goto(o.redirect);
    await record(request, 'B6', 'blocchi, oltre 24 ore', 0, 'ordine oltre 24 ore', [o.id]);
  });

  test('B7 blocchi, privacy e cookie collegate a una casella (nessuna presa visione)', async ({ request }) => {
    await prepare(request, { choices: { privacy_policy: 'field:billing_privacy', cookie_policy: 'field:billing_privacy' } });
    const o = await storeApi(page, request, mail());
    await page.goto(o.redirect);
    // nessuna spunta nota: una riga senza voci (ne' accettate ne' rifiuto), come traccia dell'ordine
    await record(request, 'B7', 'blocchi, privacy e cookie su una casella', 1, null, [o.id], { emptyFallback: true });
  });
  test('E3 pagamento rapido dalla Store API, privacy e cookie collegate a una casella', async ({ request }) => {
    await prepare(request, { choices: { privacy_policy: 'field:billing_privacy', cookie_policy: 'field:billing_privacy' } });
    const o = await storeApi(page, request, mail(), { express: true });
    await page.goto(o.redirect);
    await record(request, 'E3', 'rapido Store API, privacy su una casella', 1, null, [o.id], { emptyFallback: true });
  });

  // --- ordini fuori dal checkout (REST API, app, codice): la riserva vale solo per «checkout» e «store-api» ---
  const OUTSIDE = 'canale fuori dal checkout: serve l\'integrazione con l\'API';
  test('R1 ordine dalla REST API di WooCommerce, pagina di ringraziamento aperta dal cliente', async ({ request }) => {
    await prepare(request);
    const o = await json(request, '/avacy-diff/rest-order/');
    expect(o.created_via).toBe('rest-api');
    await page.goto(o.received_url);
    await record(request, 'R1', 'REST API, pagina vista dal cliente', 0, OUTSIDE, [o.id]);
  });
  test('R2 ordine dalla REST API con un canale proprio dell\'app', async ({ request }) => {
    await prepare(request);
    const o = await json(request, '/avacy-diff/rest-order/?via=mia-app');
    await page.goto(o.received_url);
    // WooCommerce 8.x scrive sempre rest-api; le versioni recenti tengono il canale dell'app: escluso in entrambi i casi
    expect(['mia-app', 'rest-api']).toContain(o.created_via);
    await record(request, 'R2', `REST API con canale proprio (${o.created_via})`, 0, OUTSIDE, [o.id]);
  });
  // ordini creati da codice: conta solo il canale scritto sull'ordine, con il valore esatto di WooCommerce
  for (const [id, via, expectNew, title] of [
    ['X1', '', 0, 'creato da codice senza canale'],
    ['X2', 'mia-app', 0, 'creato da un\'app con canale proprio'],
    ['X3', 'checkout', 1, 'creato da codice con canale checkout (checkout su misura)'],
    ['X4', 'store-api', 1, 'creato da codice con canale store-api'],
    ['X5', 'Checkout', 0, 'creato da codice con canale «Checkout» (maiuscola)'],
  ] as const) {
    test(`${id} ordine ${title}, pagina di ringraziamento aperta dal cliente`, async ({ request }) => {
      await prepare(request);
      const o = await json(request, `/avacy-diff/code-order/${via ? `?via=${via}` : ''}`);
      expect(o.created_via).toBe(via);
      await page.goto(o.received_url);
      await record(request, id, title, expectNew, expectNew ? null : OUTSIDE, [o.id]);
    });
  }

  // --- ordini dall'amministratore ---
  test('A1 ordine creato dall\'amministratore, pagato dal cliente da «Paga l\'ordine»', async ({ request }) => {
    await prepare(request);
    const o = await json(request, '/avacy-diff/admin-order/');
    await page.goto(o.pay_url);
    await pay(page, 'cod');
    await page.setChecked('#terms', true).catch(() => {});
    await page.click('#place_order');
    await page.waitForURL(/order-received/);
    await record(request, 'A1', 'admin, pagato dal cliente', 0, 'ordine creato dall\'amministratore', [o.id]);
  });
  test('A2 ordine creato dall\'amministratore e pagina di ringraziamento aperta dall\'amministratore', async ({ request }) => {
    await prepare(request);
    const o = await json(request, '/avacy-diff/admin-order/?status=processing');
    await admin.goto(o.received_url);
    await record(request, 'A2', 'admin, pagina vista dall\'amministratore', 0, 'ordine creato dall\'amministratore', [o.id]);
  });
  test('A3 ordine creato dall\'amministratore senza pagina di ringraziamento', async ({ request }) => {
    await prepare(request);
    const o = await json(request, '/avacy-diff/admin-order/?status=processing');
    await record(request, 'A3', 'admin, nessuna pagina', 0, null, [o.id]);
  });

  // --- ordini «in volo» durante l'aggiornamento (nel giro della versione vecchia: nessun aggiornamento) ---
  test('V1 in volo, classico: pagina di ringraziamento vista solo dopo l\'aggiornamento', async ({ request }) => {
    await toOld(request);
    await prepare(request);
    await clickWithoutThankYou(page, request, mail());
    const id = await lastOrderId(request);
    await toNew(request);
    await page.goto((await json(request, `/avacy-diff/order/?id=${id}`)).received_url);
    await record(request, 'V1', 'in volo, classico', 1, null, [id]);
  });
  test('V2 in volo, classico: pagina vista prima dell\'aggiornamento e ricaricata dopo', async ({ request }) => {
    await toOld(request);
    await prepare(request);
    await classic(page, request, mail());
    const id = await lastOrderId(request);
    await toNew(request);
    await page.reload();
    await record(request, 'V2', 'in volo, classico, ricarica dopo', 2, null, [id]);
  });
  test('V3 in volo, blocchi: pagina vista solo dopo l\'aggiornamento', async ({ request }) => {
    await toOld(request);
    await prepare(request);
    const o = await storeApi(page, request, mail());
    await toNew(request);
    await page.goto(o.redirect);
    await record(request, 'V3', 'in volo, blocchi', 0, 'ordine nato prima dell\'aggiornamento senza i segni della 1.5.x', [o.id]);
  });
  test('V4 in volo, blocchi: pagina vista prima dell\'aggiornamento e ricaricata dopo', async ({ request }) => {
    await toOld(request);
    await prepare(request);
    const o = await storeApi(page, request, mail());
    await page.goto(o.redirect);
    await toNew(request);
    await page.reload();
    await record(request, 'V4', 'in volo, blocchi, ricarica dopo', 1, null, [o.id]);
  });

  // --- plugin di terze parti (gratuiti, da wordpress.org) ---
  const CFE = 'woo-checkout-field-editor-pro/checkout-form-designer.php';
  const FLUID = 'fluid-checkout/fluid-checkout.php';
  const MC4WP = 'mailchimp-for-wp/mailchimp-for-wp.php';
  const CARTFLOWS = 'cartflows/cartflows.php';
  async function plugins(request: APIRequestContext, on: string, off = '') {
    const r = await json(request, `/avacy-diff/plugins/?on=${encodeURIComponent(on)}&off=${encodeURIComponent(off)}`);
    if (Object.keys(r.errors ?? {}).length) throw new Error('attivazione: ' + JSON.stringify(r.errors));
  }
  test('T1 Checkout Field Editor (ThemeHigh), casella di marketing spuntata', async ({ request }) => {
    await plugins(request, CFE);
    try {
      await json(request, '/avacy-diff/setup-cfe/');
      await prepare(request, { choices: { marketing: 'field:billing_marketing_cfe' } });
      await classic(page, request, mail(), { ticks: { '#billing_marketing_cfe': true } });
      await record(request, 'T1', 'Checkout Field Editor', 1, null, [await lastOrderId(request)]);
    } finally {
      await plugins(request, '', CFE);
    }
  });
  test('T2 Fluid Checkout (checkout a passi)', async ({ request }) => {
    await plugins(request, FLUID);
    try {
      await prepare(request);
      await classic(page, request, mail(), { steps: true });
      await record(request, 'T2', 'Fluid Checkout', 1, null, [await lastOrderId(request)]);
    } finally {
      await plugins(request, '', FLUID);
    }
  });
  test('T3 MC4WP, casella della newsletter spuntata', async ({ request }) => {
    await plugins(request, MC4WP);
    try {
      await json(request, '/avacy-diff/set/', { mc4wp_integrations: { woocommerce: { enabled: 1, implicit: 0, position: 'review_order_before_submit', label: 'Iscrivimi (MC4WP)' } } });
      await prepare(request, { choices: { marketing: 'field:_mc4wp_subscribe_woocommerce' } });
      await classic(page, request, mail(), { ticks: { 'input[type=checkbox][name=_mc4wp_subscribe_woocommerce]': true } });
      await record(request, 'T3', 'MC4WP', 1, null, [await lastOrderId(request)]);
    } finally {
      await plugins(request, '', MC4WP);
    }
  });
  for (const layout of ['', 'instant-checkout']) {
    const id = layout ? 'T5' : 'T4';
    test(`${id} CartFlows, layout ${layout || 'predefinito'}`, async ({ request }) => {
      await plugins(request, CARTFLOWS);
      try {
        const flow = await json(request, `/avacy-diff/setup-cartflows/?layout=${layout}`);
        await prepare(request);
        await classic(page, request, mail(), { checkoutPath: new URL(flow.url).pathname });
        await record(request, id, `CartFlows ${layout || 'predefinito'}`, 1, null, [await lastOrderId(request)]);
      } finally {
        await plugins(request, '', CARTFLOWS);
      }
    });
  }
});
