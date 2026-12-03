import { test, expect, APIRequestContext, Page } from '@playwright/test';

/**
 * Usa il blueprint `with-woo-forms`: checkout classico di WooCommerce con pagamento alla consegna,
 * la pagina dei termini e una casella di consenso facoltativa (`billing_privacy`) aggiunta da una mu-plugin.
 * Il checkout di WooCommerce è un form solo, con id vuoto.
 */

const UUID = '11111111-1111-1111-1111-111111111111';
const TYPE = 'woocommerce_checkout_form';
const UUID_RE = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/;

async function call(request: APIRequestContext, path: string, data?: Record<string, unknown>) {
  const res = data ? await request.post(path, { data }) : await request.post(path);
  if (!res.ok()) throw new Error(`${path} failed: ${res.status()} ${await res.text()}`);
}

async function consentLog(request: APIRequestContext): Promise<Array<{ body: any }>> {
  return (await (await request.get('/avacy-test-api/state')).json()).consentLog;
}

// Prepara il form come dopo un salvataggio e compila il checkout. Le scelte non indicate restano al predefinito.
type Opts = { privacy: boolean; terms: boolean; choices?: Record<string, string>; identifier?: string; noTerms?: boolean; hidden?: boolean; email?: string; switch?: 'on' | 'off'; payment?: string };

// Lo stato dell'ultimo ordine e la coda dei nuovi tentativi (mu-plugin di prova); `set` e `run` comandano il negozio.
async function orderState(request: APIRequestContext, query = ''): Promise<{ id: number; status: string; send: { status: string; uuid: string; attempt: number; seq: number } | null; sent: boolean; fallback: { status: string; uuid: string; attempt: number } | null; queued: number; queued_fallback: number; notes: string[]; meta: Array<{ key: string; value: unknown }> }> {
  return (await request.get(`/avacy-test-woo-order/${query}`)).json();
}

async function checkout(page: Page, request: APIRequestContext, opts: Opts) {
  await fillCheckout(page, request, opts);
  await page.click('#place_order');
}

// Prepara negozio e form e compila il checkout, senza inviare l'ordine.
async function fillCheckout(page: Page, request: APIRequestContext, opts: Opts) {
  await call(request, '/avacy-test-api/reset');
  await orderState(request, opts.noTerms ? '?set=no_terms' : opts.hidden ? '?set=hidden' : '?set=reset');
  const features: Record<string, string> = {};
  for (const [key, choice] of Object.entries(opts.choices ?? {})) {
    features[`avacy_${TYPE}__consent_feature_${key}`] = choice;
  }
  await call(request, '/avacy-test-api/set', {
    avacy_tenant: 'test-harness',
    avacy_webspace_id: UUID,
    avacy_api_token: 'test-token',
    avacy_enable_preemptive_block: 'off',
    [`avacy_${TYPE}__radio_enabled`]: opts.switch ?? 'on',
    avacy_form_field_wc_email: 'on',
    avacy_form_field_wc_first_name: 'on',
    ...features,
    ...(opts.identifier !== undefined ? { [`avacy_${TYPE}__form_user_identifier`]: opts.identifier } : {}),
  });
  const { product } = await (await request.get('/avacy-test-woo-info/')).json();
  await page.goto(`/?add-to-cart=${product}`);
  await page.goto('/checkout/');
  await fillForm(page, opts);
}

// Il riepilogo del checkout si ricarica via ajax dopo i campi dell'indirizzo.
const isSummary = (r: { url(): string }) => r.url().includes('wc-ajax=update_order_review');

async function fillForm(page: Page, opts: Opts) {
  const summary = page.waitForResponse(isSummary);
  await page.fill('#billing_first_name', 'Mario');
  await page.fill('#billing_last_name', 'Rossi');
  await page.selectOption('#billing_country', 'IT');
  await page.fill('#billing_address_1', 'Via Roma 1');
  await page.fill('#billing_postcode', '00100');
  await page.fill('#billing_city', 'Roma');
  await page.selectOption('#billing_state', 'RM');
  await page.fill('#billing_phone', '3331234567');
  await page.fill('#billing_email', opts.email ?? 'mario@example.com');
  // WooCommerce ricorda nella sessione la casella dell'ordine precedente: si imposta sempre lo stato voluto
  await page.setChecked('#billing_privacy', opts.privacy);
  if (opts.payment) await page.check(`#payment_method_${opts.payment}`);
  if (!opts.noTerms) await page.setChecked('#terms', opts.terms);
  await summary;
  // finito il ricalcolo, il modulo non e' piu' coperto dal velo di attesa
  await expect(page.locator('form.checkout .blockUI')).toHaveCount(0);
}

// Il registro resta a `want` per tutta la finestra: un invio in ritardo fa fallire, non passa al primo giro.
async function steady(request: APIRequestContext, want: number, ms = 3_000) {
  const end = Date.now() + ms;
  do {
    expect((await consentLog(request)).length).toBe(want);
    await new Promise((r) => setTimeout(r, 250));
  } while (Date.now() < end);
}

async function placed(page: Page, request: APIRequestContext) {
  await page.waitForURL(/order-received/, { timeout: 30_000 });
  return consentLog(request);
}

test.describe('Consensi del checkout di WooCommerce', () => {
  // Retrocompatibilità: senza scelte salvate il payload è quello di sempre.
  test('senza scelte salvate: payload di sempre, con la casella facoltativa non spuntata', async ({ page, request }) => {
    await checkout(page, request, { privacy: false, terms: true });
    const log = await placed(page, request);
    expect(log).toHaveLength(1);
    const body = log[0].body;
    expect(Object.keys(body)).toEqual(['ip_address', 'consent_type', 'optin', 'consent_data', 'identifier', 'source', 'consent_features', 'html_form', 'features_shown', 'uuid']);
    expect(body.features_shown).toEqual(['privacy_policy', 'cookie_policy']);
    expect(body.uuid).toMatch(UUID_RE);
    expect(body.optin).toBe('accepted');
    expect(body.consent_type).toBe('form');
    expect(body.source).toBe('plugin');
    expect(body.consent_features).toEqual(['privacy_policy', 'cookie_policy']);
    expect(body.identifier).toBe('mario@example.com');
    expect(body.consent_data).toEqual([
      { label: 'email', value: 'mario@example.com' },
      { label: 'first_name', value: 'Mario' },
    ]);
  });

  test('newsletter sulla casella facoltativa: parte solo se spuntata', async ({ page, request }) => {
    const choices = { newsletter: 'field:billing_privacy' };
    await checkout(page, request, { privacy: true, terms: true, choices });
    const first = (await placed(page, request))[0].body;
    expect(first.consent_features).toEqual(['privacy_policy', 'cookie_policy', 'newsletter']);
    expect(first.features_shown).toEqual(['privacy_policy', 'cookie_policy', 'newsletter']);
  });

  test('casella visibile e non spuntata: la voce e\' mostrata e non accettata (negata)', async ({ page, request }) => {
    await checkout(page, request, { privacy: false, terms: true, choices: { newsletter: 'field:billing_privacy' } });
    const body = (await placed(page, request))[0].body;
    expect(body.optin).toBe('accepted');
    expect(body.consent_features).toEqual(['privacy_policy', 'cookie_policy']);
    expect(body.features_shown).toEqual(['privacy_policy', 'cookie_policy', 'newsletter']);
  });

  test('i Termini su field:terms: spuntati, terms_and_conditions e\' accettata e mostrata', async ({ page, request }) => {
    await checkout(page, request, { privacy: false, terms: true, choices: { terms_and_conditions: 'field:terms' } });
    const body = (await placed(page, request))[0].body;
    expect(body.consent_features).toEqual(['privacy_policy', 'cookie_policy', 'terms_and_conditions']);
    expect(body.features_shown).toEqual(['privacy_policy', 'cookie_policy', 'terms_and_conditions']);
  });

  // I termini non stanno nei campi billing né nell'ordine: il plugin li legge dal checkout
  test('una casella (i termini) per privacy e cookie: spuntati, partono; la casella è obbligatoria, senza l\'ordine non parte', async ({ page, request }) => {
    const choices = { cookie_policy: 'field:terms', privacy_policy: 'field:terms' };
    await checkout(page, request, { privacy: false, terms: true, choices });
    expect((await placed(page, request))[0].body.consent_features).toEqual(['privacy_policy', 'cookie_policy']);

    await fillCheckout(page, request, { privacy: false, terms: false, choices });
    const refused = page.waitForResponse((r) => r.url().includes('wc-ajax=checkout'));
    await page.click('#place_order');
    await refused;
    await expect(page.getByRole('alert').filter({ hasText: 'terms and conditions' })).toBeVisible();
    expect(page.url()).not.toMatch(/order-received/);
    expect(await consentLog(request)).toHaveLength(0);
  });

  test('lista vuota (privacy e cookie sulla casella facoltativa, non spuntata): consenso respinto con lista vuota', async ({ page, request }) => {
    await checkout(page, request, { privacy: false, terms: true, choices: { privacy_policy: 'field:billing_privacy', cookie_policy: 'field:billing_privacy' } });
    const log = await placed(page, request);
    expect(log).toHaveLength(1);
    expect(log[0].body).toMatchObject({ optin: 'rejected', consent_features: '[]' });
  });

  // Il campo scelto nella dashboard si salva sotto avacy_woocommerce_checkout_form__form_user_identifier
  test('identificativo scelto nella dashboard: è quello a partire come identifier', async ({ page, request }) => {
    await checkout(page, request, { privacy: false, terms: true, identifier: 'first_name' });
    const log = await placed(page, request);
    expect(log).toHaveLength(1);
    expect(log[0].body.identifier).toBe('Mario');
  });

  test('identificativo scelto ma vuoto nell\'ordine (azienda): torna l\'email', async ({ page, request }) => {
    await checkout(page, request, { privacy: false, terms: true, identifier: 'company' });
    const log = await placed(page, request);
    expect(log[0].body.identifier).toBe('mario@example.com');
  });

  test('identificativo scelto che non esiste tra i dati di fatturazione: torna l\'email', async ({ page, request }) => {
    await checkout(page, request, { privacy: false, terms: true, identifier: 'campo_inesistente' });
    const log = await placed(page, request);
    expect(log[0].body.identifier).toBe('mario@example.com');
  });

  test('ricaricare «ordine ricevuto» non invia nulla di nuovo', async ({ page, request }) => {
    await checkout(page, request, { privacy: false, terms: true });
    expect(await placed(page, request)).toHaveLength(1);
    await page.reload();
    await page.goto(page.url());
    await steady(request, 1);
    const state = await orderState(request);
    expect(state.send).toMatchObject({ status: 'sent', seq: 1 });
    // il clic ha agito: nessuna riserva
    expect(state.fallback).toBeNull();
  });

  test('il consenso parte al clic, prima della pagina «ordine ricevuto»', async ({ page, request }) => {
    // la navigazione verso «ordine ricevuto» viene bloccata: la pagina non si apre mai
    let blocked = 0;
    await page.route(/order-received/, (route) => { blocked++; return route.abort(); });
    await checkout(page, request, { privacy: false, terms: true });
    await expect.poll(async () => (await consentLog(request)).length, { timeout: 30_000 }).toBe(1);
    await expect.poll(() => blocked, { timeout: 30_000 }).toBeGreaterThan(0);
    const state = await orderState(request);
    expect(['pending', 'processing', 'on-hold']).toContain(state.status);
    expect(state.send?.status).toBe('sent');
    expect(await consentLog(request)).toHaveLength(1);
  });

  // Senza pagina Termini la presa visione di privacy e cookie parte lo stesso; i Termini no
  test('senza pagina Termini e nulla spuntato: privacy e cookie in presa visione, newsletter negata', async ({ page, request }) => {
    await checkout(page, request, { privacy: false, terms: true, noTerms: true, choices: { newsletter: 'field:billing_privacy' } });
    const log = await placed(page, request);
    expect(log).toHaveLength(1);
    expect(log[0].body).toMatchObject({ optin: 'accepted', consent_features: ['privacy_policy', 'cookie_policy'], features_shown: ['privacy_policy', 'cookie_policy', 'newsletter'] });
  });

  test('senza pagina Termini, solo presa visione: un invio con privacy e cookie, senza Termini', async ({ page, request }) => {
    await checkout(page, request, { privacy: false, terms: true, noTerms: true });
    const log = await placed(page, request);
    expect(log).toHaveLength(1);
    expect(log[0].body).toMatchObject({ optin: 'accepted', consent_features: ['privacy_policy', 'cookie_policy'], features_shown: ['privacy_policy', 'cookie_policy'] });
  });

  test('senza pagina Termini, privacy su casella non spuntata e cookie in presa visione: accettata solo cookie', async ({ page, request }) => {
    await checkout(page, request, { privacy: false, terms: true, noTerms: true, choices: { privacy_policy: 'field:billing_privacy' } });
    const log = await placed(page, request);
    expect(log).toHaveLength(1);
    expect(log[0].body).toMatchObject({ optin: 'accepted', consent_features: ['cookie_policy'], features_shown: ['privacy_policy', 'cookie_policy'] });
  });

  // Il canale conta, non il nonce: l'azione propria passa da process_checkout() con nonce e termini validi.
  // Al clic nulla; la pagina di ringraziamento mette in coda la riserva, che parte dal cron.
  test('pagamento rapido simulato: nessun consenso al clic, la riserva parte dopo la pagina di ringraziamento', async ({ page, request }) => {
    await fillCheckout(page, request, { privacy: true, terms: true, choices: { newsletter: 'field:billing_privacy', terms_and_conditions: 'field:terms' } });
    const before = (await orderState(request)).id;
    const res = await page.evaluate(async () => {
      const form = document.querySelector('form.checkout') as HTMLFormElement;
      const body = new URLSearchParams(new FormData(form) as any);
      const r = await fetch('/?wc-ajax=avacy_test_express', { method: 'POST', body });
      return r.json();
    });
    expect(res.result).toBe('success');
    expect((await orderState(request)).id).toBeGreaterThan(before);
    await page.goto(res.redirect);
    await steady(request, 0);
    const queued = await orderState(request);
    expect(queued.send).toBeNull();
    expect(queued.fallback).toMatchObject({ status: 'queued', attempt: 0 });
    expect(queued.queued_fallback).toBe(1);
    const after = await orderState(request, '?run=fallback');
    expect(after.fallback?.status).toBe('sent');
    const log = await consentLog(request);
    expect(log).toHaveLength(1);
    const body = log[0].body;
    // presa visione e spunta vera della newsletter; mai i Termini, voci mostrate non note
    expect(body.consent_features).toEqual(['privacy_policy', 'cookie_policy', 'newsletter']);
    expect(body).not.toHaveProperty('features_shown');
    expect(body.uuid).toBe(after.fallback!.uuid);
    expect(body.source).toBe('plugin');
    expect(body.html_form).toContain('Consent recorded from the order confirmation page. The customer may not have been shown the consent checkboxes.');
    expect(body.html_form).toContain('data-avacy-recorded="order-confirmation"');
    for (const personal of ['mario', 'Mario', 'Rossi', 'Via Roma', '3331234567']) expect(body.html_form).not.toContain(personal);
    // ricarica: nessuna nuova coda (l'azione di prima resta, la riserva l'ha gia' eseguita a mano), nessun nuovo invio
    const pending = (await orderState(request)).queued_fallback;
    await page.reload();
    expect((await orderState(request)).queued_fallback).toBe(pending);
    await orderState(request, '?run=fallback');
    await steady(request, 1);
  });

  test('blocchi (Store API): la pagina di ringraziamento mette in coda la riserva, presa visione sola', async ({ page, request }) => {
    await call(request, '/avacy-test-api/reset');
    await orderState(request, '?set=reset');
    await call(request, '/avacy-test-api/set', {
      avacy_tenant: 'test-harness', avacy_webspace_id: UUID, avacy_api_token: 'test-token', avacy_enable_preemptive_block: 'off',
      [`avacy_${TYPE}__radio_enabled`]: 'on', avacy_form_field_wc_email: 'on', [`avacy_${TYPE}__consent_feature_newsletter`]: 'field:billing_privacy',
    });
    await asGuest(page);
    const { product } = await (await request.get('/avacy-test-woo-info/')).json();
    await page.goto(`/?add-to-cart=${product}`);
    const res = await page.evaluate(async () => {
      const cart = await fetch('/?rest_route=/wc/store/v1/cart');
      const addr = { first_name: 'Mario', last_name: 'Rossi', address_1: 'Via Roma 1', city: 'Roma', postcode: '00100', country: 'IT', state: 'RM', phone: '3331234567' };
      const r = await fetch('/?rest_route=/wc/store/v1/checkout', { method: 'POST', headers: { 'Content-Type': 'application/json', Nonce: cart.headers.get('Nonce') || '' },
        body: JSON.stringify({ billing_address: { ...addr, email: 'mario@example.com' }, shipping_address: addr, payment_method: 'cod' }) });
      return r.json();
    });
    expect(res.order_id).toBeGreaterThan(0);
    await steady(request, 0, 1_000);
    await page.goto(res.payment_result.redirect_url);
    expect((await orderState(request)).fallback?.status).toBe('queued');
    await orderState(request, '?run=fallback');
    const log = await consentLog(request);
    expect(log).toHaveLength(1);
    expect(log[0].body).toMatchObject({ optin: 'accepted', consent_features: ['privacy_policy', 'cookie_policy'], identifier: 'mario@example.com', source: 'plugin' });
    expect(log[0].body).not.toHaveProperty('features_shown');
    expect(log[0].body.html_form).toContain('data-avacy-channel="store-api"');
  });

  // L'IP lo sceglie WooCommerce alla creazione dell'ordine: X-Real-IP, poi il primo di X-Forwarded-For, poi la connessione
  for (const [name, headers, want] of [
    ['X-Real-IP prima di X-Forwarded-For', { 'X-Real-IP': '203.0.113.10', 'X-Forwarded-For': '198.51.100.20' }, '203.0.113.10'],
    ['senza X-Real-IP, il primo di X-Forwarded-For', { 'X-Forwarded-For': '198.51.100.20, 10.0.0.1' }, '198.51.100.20'],
    ['senza intestazioni, la connessione', {}, '127.0.0.1'],
  ] as const) {
    test(`IP inviato: ${name}`, async ({ page, request }) => {
      await page.setExtraHTTPHeaders(headers);
      await checkout(page, request, { privacy: false, terms: true });
      const log = await placed(page, request);
      expect(log).toHaveLength(1);
      expect(log[0].body.ip_address).toBe(want);
    });
  }

  test('switch Save spento: nessun invio, l\'ordine arriva', async ({ page, request }) => {
    await checkout(page, request, { privacy: false, terms: true, switch: 'off' });
    expect(await placed(page, request)).toHaveLength(0);
    expect((await orderState(request)).send).toBeNull();
  });

  test('html_form: solo la parte del consenso, senza dati personali', async ({ page, request }) => {
    await checkout(page, request, { privacy: true, terms: true, choices: { newsletter: 'field:billing_privacy' } });
    const html = (await placed(page, request))[0].body.html_form as string;
    expect(html).toContain('billing_privacy');
    expect(html).toContain('Accetto la privacy');
    for (const personal of ['mario', 'Mario', 'Rossi', 'Via Roma', '3331234567', '00100']) {
      expect(html).not.toContain(personal);
    }
  });

  test('archivio con errore temporaneo (503): invio in coda con lo stesso uuid, ordine non bloccato; il nuovo tentativo riesce', async ({ page, request }) => {
    await call(request, '/avacy-test-api/reset');
    await call(request, '/avacy-test-api/set', { avacy_test_consent_status: 503 });
    // il reset dentro checkout() toglie lo stato: lo si rimette dopo, prima del clic
    await fillCheckout(page, request, { privacy: false, terms: true });
    await call(request, '/avacy-test-api/set', { avacy_test_consent_status: 503 });
    await page.click('#place_order');
    const log = await placed(page, request);
    expect(log).toHaveLength(1);
    const state = await orderState(request);
    expect(state.send).toMatchObject({ status: 'queued', attempt: 1 });
    expect(state.send!.uuid).toBe(log[0].body.uuid);
    expect(state.queued).toBe(1);
    expect(state.sent).toBe(false);

    await call(request, '/avacy-test-api/set', { avacy_test_consent_status: 201 });
    const after = await orderState(request, '?run=retry');
    expect(after.send?.status).toBe('sent');
    const log2 = await consentLog(request);
    expect(log2).toHaveLength(2);
    expect(log2[1].body.uuid).toBe(log2[0].body.uuid);
  });

  // I dati della persona partono nel corpo, ma sull'ordine non restano dopo un esito definitivo
  const PERSON = ['mario@example.com', 'Mario', 'Rossi', '3331234567', '127.0.0.1'];
  async function personFields(request: APIRequestContext) {
    await call(request, '/avacy-test-api/set', { avacy_form_field_wc_last_name: 'on', avacy_form_field_wc_phone: 'on' });
  }
  // solo i meta scritti dal plugin: quelli di WooCommerce (indirizzo, IP del cliente) restano suoi
  function leaks(meta: Array<{ key: string; value: unknown }>) {
    // l'host del sito di prova (127.0.0.1:9405) compare nei link della privacy: non e' l'IP della persona
    const text = JSON.stringify(meta.filter((m) => m.key.startsWith('_avacy'))).split('127.0.0.1:9405').join('');
    return PERSON.filter((p) => text.includes(p));
  }

  test('dati della persona: nel corpo inviato sì, sull\'ordine no dopo l\'invio', async ({ page, request }) => {
    await fillCheckout(page, request, { privacy: true, terms: true, choices: { newsletter: 'field:billing_privacy' } });
    await personFields(request);
    await page.click('#place_order');
    const log = await placed(page, request);
    expect(log).toHaveLength(1);
    const sentBody = JSON.stringify(log[0].body);
    for (const p of ['mario@example.com', 'Mario', 'Rossi', '3331234567']) expect(sentBody).toContain(p);
    const state = await orderState(request);
    expect(state.send).toMatchObject({ status: 'sent', uuid: log[0].body.uuid, seq: 1 });
    expect(state.sent).toBe(true);
    expect(state.meta.map((m) => m.key)).toEqual(expect.arrayContaining(['_avacy_consent_click', '_avacy_consent_send', '_avacy_consent_sent']));
    expect(leaks(state.meta)).toEqual([]);
    expect(state.notes.filter((n) => n.includes('consent not recorded'))).toEqual([]);
  });

  test('dati della persona: in coda sull\'ordine non c\'e\' nulla, il nuovo tentativo parte con lo stesso uuid e lo stesso corpo', async ({ page, request }) => {
    await fillCheckout(page, request, { privacy: false, terms: true, choices: { newsletter: 'field:billing_privacy' } });
    await personFields(request);
    await call(request, '/avacy-test-api/set', { avacy_test_consent_status: 503 });
    await page.click('#place_order');
    const log = await placed(page, request);
    expect(log).toHaveLength(1);
    const queued = await orderState(request);
    expect(queued.send?.status).toBe('queued');
    expect(leaks(queued.meta)).toEqual([]);
    await call(request, '/avacy-test-api/set', { avacy_test_consent_status: 201 });
    const after = await orderState(request, '?run=retry');
    expect(after.send?.status).toBe('sent');
    const log2 = await consentLog(request);
    expect(log2).toHaveLength(2);
    // stesso corpo, uuid compreso: l'archivio riconosce il doppione
    expect(log2[1].body).toEqual(log[0].body);
    for (const key of ['uuid', 'consent_data', 'identifier', 'ip_address', 'consent_features', 'features_shown']) {
      expect(log2[1].body[key]).toEqual(log[0].body[key]);
    }
    expect(log2[1].body.identifier).toBe('mario@example.com');
    expect(leaks(after.meta)).toEqual([]);
  });

  test('dati della persona: archivio che rifiuta (401), sull\'ordine non restano', async ({ page, request }) => {
    await fillCheckout(page, request, { privacy: false, terms: true });
    await personFields(request);
    await call(request, '/avacy-test-api/set', { avacy_test_consent_status: 401 });
    await page.click('#place_order');
    await placed(page, request);
    const state = await orderState(request);
    expect(state.send?.status).toBe('not_sent');
    expect(leaks(state.meta)).toEqual([]);
    // la nota porta solo il codice, senza dati della persona
    const notes = state.notes.filter((n) => n.includes('consent not recorded'));
    expect(notes).toEqual(['Avacy: consent not recorded (code 401).']);
    expect(PERSON.filter((p) => state.notes.join(' ').includes(p))).toEqual([]);
  });

  test('archivio con timeout (408): invio in coda, nessuna nota', async ({ page, request }) => {
    await fillCheckout(page, request, { privacy: false, terms: true });
    await call(request, '/avacy-test-api/set', { avacy_test_consent_status: 408 });
    await page.click('#place_order');
    await placed(page, request);
    const state = await orderState(request);
    expect(state.send).toMatchObject({ status: 'queued', attempt: 1 });
    expect(state.queued).toBe(1);
    expect(state.notes.filter((n) => n.includes('consent not recorded'))).toEqual([]);
  });

  test('errore di rete: va in coda, l\'ordine arriva', async ({ page, request }) => {
    await fillCheckout(page, request, { privacy: false, terms: true });
    await call(request, '/avacy-test-api/set', { avacy_test_consent_status: 0 });
    await page.click('#place_order');
    await placed(page, request);
    expect((await orderState(request)).send?.status).toBe('queued');
  });

  test('archivio che rifiuta (401): «non inviato», nessun nuovo tentativo, l\'ordine arriva', async ({ page, request }) => {
    await fillCheckout(page, request, { privacy: false, terms: true });
    await call(request, '/avacy-test-api/set', { avacy_test_consent_status: 401 });
    await page.click('#place_order');
    expect(await placed(page, request)).toHaveLength(1);
    const state = await orderState(request);
    expect(state.send?.status).toBe('not_sent');
    expect(state.queued).toBe(0);
  });

  test('ordine ripreso dopo un pagamento fallito, stesse spunte: nessun secondo invio', async ({ page, request }) => {
    await checkout(page, request, { privacy: false, terms: true, payment: 'avacy_fail' });
    await expect.poll(async () => (await consentLog(request)).length, { timeout: 30_000 }).toBe(1);
    await expect(page.getByRole('alert').filter({ hasText: 'Pagamento di prova rifiutato' })).toContainText('Pagamento di prova rifiutato');
    const first = await orderState(request);
    expect(page.url()).not.toMatch(/order-received/);
    await page.check('#payment_method_cod');
    await page.click('#place_order');
    await page.waitForURL(/order-received/, { timeout: 30_000 });
    expect((await orderState(request)).id).toBe(first.id); // lo stesso ordine
    expect(await consentLog(request)).toHaveLength(1);
  });

  // Caselle nei gruppi che si aprono a richiesta: spedizione (altro indirizzo) e account (registrazione al checkout).
  // L'ambiente di prova e' sempre collegato come amministratore: la mu-plugin tratta come ospite chi ha questo cookie.
  const HIDDEN = { marketing: 'field:shipping_privacy', profiling: 'field:account_privacy' };
  const BASE = ['privacy_policy', 'cookie_policy'];

  async function asGuest(page: Page) {
    await page.context().addCookies([{ name: 'avacy_test_guest', value: '1', url: 'http://127.0.0.1:9405' }]);
  }
  async function openShipping(page: Page, open: boolean) {
    await page.setChecked('#ship-to-different-address-checkbox', open);
    if (open) {
      await page.fill('#shipping_first_name', 'Luigi');
      await page.fill('#shipping_last_name', 'Bianchi');
      await page.selectOption('#shipping_country', 'IT');
      await page.fill('#shipping_address_1', 'Via Milano 2');
      await page.fill('#shipping_postcode', '20100');
      await page.fill('#shipping_city', 'Milano');
      await page.selectOption('#shipping_state', 'MI');
      // il gruppo spedizione ha un suo telefono, obbligatorio come quello di fatturazione
      await page.fill('#shipping_phone', '3337654321');
    }
  }
  async function hiddenCheckout(page: Page, request: APIRequestContext, ship: 'closed' | 'open' | 'ticked', account: 'closed' | 'open' | 'ticked') {
    await asGuest(page);
    // un indirizzo e-mail nuovo a ogni giro: con l'account l'e-mail diventa un utente
    const email = `mario.${Date.now()}@example.com`;
    await fillCheckout(page, request, { privacy: false, terms: true, hidden: true, choices: HIDDEN, email });
    await openShipping(page, ship !== 'closed');
    if (ship === 'ticked') await page.check('#shipping_privacy');
    await page.setChecked('#createaccount', account !== 'closed');
    if (account === 'ticked') await page.check('#account_privacy');
    await page.click('#place_order');
    return placed(page, request);
  }

  test('caselle nei gruppi spedizione e account chiusi: voci ne\' accettate ne\' mostrate', async ({ page, request }) => {
    await asGuest(page);
    await fillCheckout(page, request, { privacy: false, terms: true, hidden: true, choices: HIDDEN, email: `mario.${Date.now()}@example.com` });
    // si aprono i gruppi e si spunta, poi si richiudono: la spunta nascosta non vale
    await openShipping(page, true);
    await page.check('#shipping_privacy');
    await page.check('#createaccount');
    await page.check('#account_privacy');
    await page.uncheck('#createaccount');
    await openShipping(page, false);
    await page.click('#place_order');
    const body = (await placed(page, request))[0].body;
    expect(body.consent_features).toEqual(BASE);
    expect(body.features_shown).toEqual(BASE);
  });

  test('gruppo spedizione aperto, casella non spuntata: voce mostrata e non accettata', async ({ page, request }) => {
    const log = await hiddenCheckout(page, request, 'open', 'closed');
    expect(log).toHaveLength(1);
    expect(log[0].body.consent_features).toEqual(BASE);
    expect(log[0].body.features_shown).toEqual([...BASE, 'marketing']);
  });

  test('gruppo spedizione aperto, casella spuntata: voce accettata e mostrata', async ({ page, request }) => {
    const log = await hiddenCheckout(page, request, 'ticked', 'closed');
    expect(log).toHaveLength(1);
    expect(log[0].body.consent_features).toEqual([...BASE, 'marketing']);
    expect(log[0].body.features_shown).toEqual([...BASE, 'marketing']);
  });

  // WooCommerce crea l'account (e fa entrare la persona) prima dell'ordine: il gruppo account era comunque a video.
  test('gruppo account aperto, casella non spuntata: voce mostrata e non accettata', async ({ page, request }) => {
    const log = await hiddenCheckout(page, request, 'closed', 'open');
    expect(log).toHaveLength(1);
    expect(log[0].body.consent_features).toEqual(BASE);
    expect(log[0].body.features_shown).toEqual([...BASE, 'profiling']);
  });

  test('gruppo account aperto, casella spuntata: voce accettata e mostrata', async ({ page, request }) => {
    const log = await hiddenCheckout(page, request, 'closed', 'ticked');
    expect(log).toHaveLength(1);
    expect(log[0].body.consent_features).toEqual([...BASE, 'profiling']);
    expect(log[0].body.features_shown).toEqual([...BASE, 'profiling']);
  });

  // Un ordine creato dall'amministratore e pagato dal cliente dalla pagina «paga l'ordine» non e' un clic sul checkout
  test('ordine dell\'amministratore pagato da «paga l\'ordine»: nessun consenso parte', async ({ page, request }) => {
    await call(request, '/avacy-test-api/reset');
    await call(request, '/avacy-test-api/set', {
      avacy_tenant: 'test-harness', avacy_webspace_id: UUID, avacy_api_token: 'test-token', avacy_enable_preemptive_block: 'off',
      [`avacy_${TYPE}__radio_enabled`]: 'on', avacy_form_field_wc_email: 'on',
    });
    await orderState(request, '?set=reset');
    const created = await (await request.get('/avacy-test-woo-order/?run=admin_order')).json();
    // gli agganci del checkout sono partiti fuori dal suo modulo: canale salvato come no, nessun invio
    const atCreate = await orderState(request);
    expect(atCreate.id).toBe(created.id);
    expect(atCreate.meta.find((m) => m.key === '_avacy_consent_click')?.value).toEqual({ channel: false });
    expect(atCreate.send).toBeNull();
    await steady(request, 0, 1_000);
    await asGuest(page);
    await page.goto(created.pay_url);
    await page.check('#payment_method_cod');
    await page.check('#terms');
    await page.click('#place_order');
    await page.waitForURL(/order-received/, { timeout: 30_000 });
    const state = await orderState(request);
    expect(state.id).toBe(created.id);
    expect(state.send).toBeNull();
    // anche la riserva lo esclude: ordine creato dall'amministratore
    expect(state.fallback).toBeNull();
    await orderState(request, '?run=fallback');
    await steady(request, 0);
  });

  test('la dashboard offre i termini e la casella aggiunta, con la loro obbligatorietà', async ({ page, request }) => {
    await call(request, '/avacy-test-api/reset');
    await orderState(request, '?set=reset'); // spegne le caselle dei gruppi nascosti
    await call(request, '/avacy-test-api/set', { avacy_tenant: 'test-harness', avacy_webspace_id: UUID, avacy_api_token: 'test-token', avacy_enable_preemptive_block: 'off' });
    await page.goto('/wp-admin/admin.php?page=avacy-plugin-settings');
    await page.waitForSelector('.wrap:not(.hide)');
    await page.locator('sl-tab:has-text("Consent Archive")').click();
    const options = page.locator('table.AvacyForms sl-select[name$="_consent_feature_newsletter"] sl-option');
    expect(await options.evaluateAll((os) => os.map((o) => `${o.getAttribute('value')}=${o.getAttribute('data-required')}`)))
      .toEqual(['none=null', 'field:billing_privacy=0', 'field:terms=1']);
  });

  // Il campo `company` ha sostituito `company_name`: la scelta vecchia non accende la casella nuova e la pagina si apre
  test('la dashboard con l\'opzione vecchia company_name: si apre senza errori e la casella di company non e\' spuntata', async ({ page, request }) => {
    await call(request, '/avacy-test-api/reset');
    await orderState(request, '?set=reset');
    await call(request, '/avacy-test-api/set', { avacy_tenant: 'test-harness', avacy_webspace_id: UUID, avacy_api_token: 'test-token', avacy_enable_preemptive_block: 'off', avacy_form_field_wc__company_name: 'on', avacy_form_field_wc__phone: 'on' });
    const errors: string[] = [];
    page.on('pageerror', (e) => errors.push(e.message));
    await page.goto('/wp-admin/admin.php?page=avacy-plugin-settings');
    await page.waitForSelector('.wrap:not(.hide)');
    await page.locator('sl-tab:has-text("Consent Archive")').click();
    const group = page.locator('#avacy-form-woocommerce_checkout_form_');
    await expect(group.locator('sl-checkbox[name="avacy_form_field_wc__phone"]')).toHaveAttribute('checked', '');
    const company = group.locator('sl-checkbox[name="avacy_form_field_wc__company"]');
    await expect(company).toHaveCount(1);
    await expect(company).not.toHaveAttribute('checked', /.*/);
    await expect(group.locator('sl-checkbox[name="avacy_form_field_wc__company_name"]')).toHaveCount(0);
    await expect(group.locator('sl-checkbox[name="avacy_form_field_wc__province"]')).toHaveCount(0);
    await expect(group.locator('sl-checkbox[name="avacy_form_field_wc__state"]')).toHaveCount(1);
    expect(errors).toEqual([]);
  });
});
