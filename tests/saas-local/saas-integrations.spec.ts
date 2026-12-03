import { test, expect, Page, APIRequestContext } from '@playwright/test';
import {
  env, guardBrowser, wpState, tinker, controlOk, controlPost, setupForm, sending, consentsOf, submitCf7, decodeBody, Sent, FormSetup,
} from './support/helpers';

/**
 * Fotografia di oggi, integrazione per integrazione: cosa il plugin invia e cosa il SaaS locale salva.
 * WooCommerce (checkout classico), HTML Forms e WPForms Lite sono veri; Avada ed Elementor Pro sono
 * a pagamento e sono simulati dalla mu-plugin, che lancia i loro hook veri con i dati nella loro forma.
 * Crea una Access Key nuova (il SaaS accetta solo l'ultima): deve girare dopo plugin-to-saas.spec.ts,
 * che collega il sito dalla dashboard con la chiave del giro (i file girano in ordine alfabetico).
 */

const PAYLOAD_KEYS = ['ip_address', 'consent_type', 'optin', 'consent_data', 'identifier', 'source', 'consent_features'];
const WITH_SHOWN = [...PAYLOAD_KEYS, 'features_shown']; // i form che mandano le voci mostrate
const WITH_UUID = [...WITH_SHOWN, 'uuid']; // WooCommerce manda anche un uuid stabile per invio
const UUID_RE = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/;
const ACK = ['privacy_policy', 'cookie_policy']; // in «presa visione» di partenza: partono sempre

// shown: le voci mostrate attese nel corpo; uuid: il corpo porta l'uuid e la riga salvata ha lo stesso
type Want = { uuid?: boolean; optin: 'accepted' | 'rejected'; features: string[]; shown?: string[]; data: { label: string; value: string }[]; identifier: string };

let ids: Record<string, any> = {};
let forms: Record<string, number> = {};
const uid = (tag: string) => `${tag}-${Date.now()}-${Math.floor(Math.random() * 1e4)}@example.com`;
const byLabel = (a: { label: string }, b: { label: string }) => a.label.localeCompare(b.label);

// un solo POST, 201, il corpo come oggi; poi la riga in archivio con gli stessi valori
async function expectArchived(sent: Sent, want: Want) {
  expect(sent.statuses).toEqual(['201']);
  expect(sent.bodies).toHaveLength(1);
  const { keys, body } = sent.bodies[0];
  expect(keys).toEqual(want.uuid ? WITH_UUID : want.shown ? WITH_SHOWN : PAYLOAD_KEYS);
  expect(body.ip_address).toBe('127.0.0.1');
  expect(body.consent_type).toBe('form');
  expect(body.source).toBe('plugin');
  expect(body.optin).toBe(want.optin);
  expect(body.identifier).toBe(want.identifier);
  // lista vuota: il plugin manda la stringa '[]', perché un array vuoto sparirebbe dal corpo
  expect(body.consent_features).toEqual(want.features.length ? want.features : '[]');
  // anche vuote partono: '[]' come consent_features
  if (want.shown) expect(body.features_shown).toEqual(want.shown.length ? want.shown : '[]');
  expect([...(body.consent_data ?? [])].sort(byLabel)).toEqual([...want.data].sort(byLabel));

  await expect.poll(async () => (await consentsOf(want.identifier)).length).toBe(1);
  const [row] = await consentsOf(want.identifier);
  expect(row.consent_type).toBe('form');
  expect(row.source).toBe('plugin');
  expect(row.ip_address).toBe('127.0.0.1');
  // dallo step 3 del SaaS (#1242) per i form la riga porta sempre submit, qualunque optin arrivi nel corpo (la scelta la dicono le voci)
  expect(row.optin).toBe('submit');
  expect(row.consent_features).toEqual(want.features);
  // il SaaS ora salva le voci mostrate (le accettate sono incluse fra le mostrate; l'ordine non conta). Senza voci nel corpo: non noto
  if (want.shown) expect([...(row.features_shown ?? [])].sort()).toEqual([...want.shown].sort());
  else expect(row.features_shown ?? null).toBeNull();
  if (want.uuid) {
    expect(body.uuid).toMatch(UUID_RE);
    expect(row.uuid).toBe(body.uuid);
  }
  expect(row.domain).toContain('127.0.0.1'); // dal Referer: home_url() del sito
  expect(String(row.html_form ?? '').length).toBeGreaterThan(0); // la prova del form
  // il SaaS salva come null i valori vuoti
  expect([...row.consent_data].sort(byLabel)).toEqual(want.data.map((d) => ({ ...d, value: d.value === '' ? null : d.value })).sort(byLabel));
  return row;
}

// Save spento: il form si invia ma non parte nulla. Prima una prova che lo stesso invio, acceso, arriva.
async function expectSilentWhenOff(request: APIRequestContext, cfg: FormSetup, submit: (email: string, expected: number) => Promise<Sent>) {
  await setupForm(request, cfg);
  const on = uid('save-acceso');
  expect((await submit(on, 1)).statuses).toEqual(['201']);
  await setupForm(request, { ...cfg, enabled: false });
  const off = uid('save-spento');
  expect((await submit(off, 0)).statuses).toEqual([]);
  expect(await consentsOf(off)).toEqual([]);
}

// non in serie: ogni test prepara il suo form, e un errore non deve nascondere gli altri
test.beforeAll(async ({ request }) => {
  const s = await wpState(request);
  ids = s.integrations;
  forms = s.forms;
  for (const k of ['html_forms', 'wpforms', 'avada', 'woo_product']) expect(ids[k], k).toBeGreaterThan(0);
  // Access Key nuova sul SaaS locale e sito collegato
  const ws = env('SAAS_WEBSPACE_ID');
  const key = tinker(`tenancy()->initialize('${env('SAAS_TENANT')}'); $w=App\\WebSpace::find(${ws}); echo $w->createToken('integrations', ['domains_groups:${ws}'])->plainTextToken;`);
  expect(key).toMatch(/^\d+\|/);
  await controlOk(request, 'credentials', { webspaceKey: `${env('SAAS_TENANT')}|${env('SAAS_WEBSPACE_UUID')}`, webspaceId: ws, apiToken: key });
});

test.beforeEach(async ({ context }) => {
  await guardBrowser(context);
});

// --- HTML Forms (vero) --------------------------------------------------------------------
test.describe('HTML Forms', () => {
  const setup = (request: APIRequestContext, features: Record<string, string> = {}, fields = ['email', 'nome']) =>
    setupForm(request, { type: 'HTML Forms', id: ids.html_forms, ident: 'email', fields, features });

  async function submit(page: Page, email: string, ticks: string[] = [], expected = 1, name = 'Anna') {
    return sending(async () => {
      await page.goto('/hf-saas/');
      await page.fill('form.hf-form input[name=EMAIL]', email);
      await page.fill('form.hf-form input[name=NOME]', name);
      for (const t of ticks) await page.check(`form.hf-form input[type=checkbox][name=${t}]`);
      await page.click('form.hf-form input[type=submit]');
      await expect(page.locator('form.hf-form .hf-message-success')).toBeVisible();
    }, expected);
  }

  test('switch Save spento: nessun consenso', async ({ page, request }) => {
    await expectSilentWhenOff(request, { type: 'HTML Forms', id: ids.html_forms, ident: 'email', fields: ['email'] }, (e, n) => submit(page, e, [], n));
  });

  test('due caselle su due voci, valore con accenti e HTML: voci nell\'ordine della mappa, tag tolti', async ({ page, request }) => {
    await setup(request, { marketing: 'field:optin', newsletter: 'field:news' });
    const email = uid('hf-due');
    await expectArchived(await submit(page, email, ['NEWS', 'OPTIN'], 1, "Zoë D'Àrco <b>bis</b>"),
      { optin: 'accepted', features: [...ACK, 'newsletter', 'marketing'], shown: [...ACK, 'newsletter', 'marketing'], identifier: email, data: [{ label: 'email', value: email }, { label: 'nome', value: "Zoë D'Àrco bis" }] });
  });

  test('casella newsletter spuntata: newsletter dopo privacy e cookie', async ({ page, request }) => {
    await setup(request, { newsletter: 'field:news' });
    const email = uid('hf-si');
    await expectArchived(await submit(page, email, ['NEWS']), { optin: 'accepted', features: [...ACK, 'newsletter'], shown: [...ACK, 'newsletter'], identifier: email, data: [{ label: 'email', value: email }, { label: 'nome', value: 'Anna' }] });
  });

  test('casella non spuntata: solo presa visione; la casella tra i dati parte vuota e il SaaS la salva null', async ({ page, request }) => {
    await setup(request, { newsletter: 'field:news' }, ['email', 'news']);
    const email = uid('hf-no');
    await expectArchived(await submit(page, email), { optin: 'accepted', features: ACK, shown: [...ACK, 'newsletter'], identifier: email, data: [{ label: 'email', value: email }, { label: 'news', value: '' }] });
  });

  test('campo nascosto a 0 prima della casella con lo stesso nome: non spuntata, il dato vale "0"', async ({ page, request }) => {
    await setup(request, { newsletter: 'field:optin' }, ['email', 'optin']);
    const email = uid('hf-nascosto');
    await expectArchived(await submit(page, email), { optin: 'accepted', features: ACK, shown: [...ACK, 'newsletter'], identifier: email, data: [{ label: 'email', value: email }, { label: 'optin', value: '0' }] });
  });

  test('casella collegata che non è nel form: la caratteristica non parte', async ({ page, request }) => {
    await setup(request, { newsletter: 'field:assente' });
    const email = uid('hf-assente');
    await expectArchived(await submit(page, email, ['NEWS']), { optin: 'accepted', features: ACK, shown: ACK, identifier: email, data: [{ label: 'email', value: email }, { label: 'nome', value: 'Anna' }] });
  });

  test('lista vuota (privacy e cookie sulla casella, non spuntata): consenso respinto, salvato con lista vuota', async ({ page, request }) => {
    await setup(request, { privacy_policy: 'field:news', cookie_policy: 'field:news' });
    const email = uid('hf-vuota');
    await expectArchived(await submit(page, email), { optin: 'rejected', features: [], shown: ACK, identifier: email, data: [{ label: 'email', value: email }, { label: 'nome', value: 'Anna' }] });
  });

  test('voce su "nessun campo" con la casella spuntata: né accettata né mostrata', async ({ page, request }) => {
    await setup(request, { newsletter: 'none' });
    const email = uid('hf-nessuno');
    await expectArchived(await submit(page, email, ['NEWS']), { optin: 'accepted', features: ACK, shown: ACK, identifier: email, data: [{ label: 'email', value: email }, { label: 'nome', value: 'Anna' }] });
  });
});

// --- WPForms Lite (vero) ------------------------------------------------------------------
test.describe('WPForms', () => {
  const setup = (request: APIRequestContext, features: Record<string, string> = {}, fields = ['email', 'nome']) =>
    setupForm(request, { type: 'WP Forms', id: ids.wpforms, ident: 'email', fields, features });

  async function submit(page: Page, email: string, news: boolean, expected = 1) {
    return sending(async () => {
      await page.goto('/wpf-saas/');
      await page.fill('input[name="wpforms[fields][1]"]', email);
      await page.fill('input[name="wpforms[fields][2]"]', 'Bruno');
      if (news) await page.check('input[name="wpforms[fields][3][]"]');
      await page.check('input[name="wpforms[fields][4][]"]'); // gdpr-checkbox: sempre obbligatoria
      await Promise.all([page.waitForLoadState('load'), page.click('form.wpforms-form button[type=submit]')]);
      await expect(page.locator('.wpforms-confirmation-container-full')).toBeVisible();
    }, expected);
  }
  const data = (email: string) => [{ label: 'email', value: email }, { label: 'nome', value: 'Bruno' }];

  test('switch Save spento: nessun consenso', async ({ page, request }) => {
    await expectSilentWhenOff(request, { type: 'WP Forms', id: ids.wpforms, ident: 'email', fields: ['email'] }, (e, n) => submit(page, e, false, n));
  });

  test('casella newsletter spuntata (chiave id:3): newsletter dopo privacy e cookie', async ({ page, request }) => {
    await setup(request, { newsletter: 'field:id:3' });
    const email = uid('wpf-si');
    await expectArchived(await submit(page, email, true), { optin: 'accepted', features: [...ACK, 'newsletter'], shown: [...ACK, 'newsletter'], identifier: email, data: data(email) });
  });

  test('casella non spuntata: solo presa visione', async ({ page, request }) => {
    await setup(request, { newsletter: 'field:id:3' });
    const email = uid('wpf-no');
    await expectArchived(await submit(page, email, false), { optin: 'accepted', features: ACK, shown: [...ACK, 'newsletter'], identifier: email, data: data(email) });
  });

  test('gdpr-checkbox collegata alla privacy: parte, è sempre spuntata', async ({ page, request }) => {
    await setup(request, { privacy_policy: 'field:id:4' });
    const email = uid('wpf-gdpr');
    await expectArchived(await submit(page, email, false), { optin: 'accepted', features: ACK, shown: ACK, identifier: email, data: data(email) });
  });

  test('lista vuota (privacy e cookie sulla casella, non spuntata): consenso respinto, salvato con lista vuota', async ({ page, request }) => {
    await setup(request, { privacy_policy: 'field:id:3', cookie_policy: 'field:id:3' });
    const email = uid('wpf-vuota');
    await expectArchived(await submit(page, email, false), { optin: 'rejected', features: [], shown: ['privacy_policy', 'cookie_policy'], identifier: email, data: data(email) });
  });

  test('voce su «nessun campo» (newsletter spuntata): né accettata né mostrata', async ({ page, request }) => {
    await setup(request, { newsletter: 'none' });
    const email = uid('wpf-nessuno');
    await expectArchived(await submit(page, email, true), { optin: 'accepted', features: ACK, shown: ACK, identifier: email, data: data(email) });
  });

  // Comportamento di oggi, probabile difetto: l'identificativo si legge solo scorrendo i campi dati, quindi
  // senza dati parte null; senza identificativo né dati il SaaS risponde 422 e il consenso si perde.
  test('solo identificativo, nessun campo dati: identificativo null, il SaaS risponde 422', async ({ page, request }) => {
    await setup(request, {}, []);
    const email = uid('wpf-solo-id');
    const sent = await submit(page, email, false);
    expect(sent.statuses).toEqual(['422']);
    expect(sent.bodies[0].body.identifier).toBeUndefined();
    expect(sent.bodies[0].body.consent_data).toBeUndefined();
    expect(await consentsOf(email)).toEqual([]);
  });
});

// --- WooCommerce, checkout classico (vero) ---------------------------------------------------
test.describe('WooCommerce checkout classico', () => {
  const FORM = { type: 'WooCommerce Checkout Form', id: '', ident: 'email' };
  const setup = (request: APIRequestContext, features: Record<string, string> = {}) =>
    setupForm(request, { ...FORM, fields: ['first_name', 'email'], features });

  type Opts = { terms?: boolean | null; pay?: string; place?: boolean };

  // Compila il checkout. box: casella facoltativa «billing_privacy»; terms: casella dei Termini (null = non c'e').
  // pay: metodo di pagamento. place: false = si compila soltanto, senza cliccare.
  async function fill(page: Page, email: string, box: boolean, o: Opts = {}) {
    await page.goto(`/?add-to-cart=${ids.woo_product}`);
    await page.goto('/checkout/');
    await page.fill('#billing_first_name', 'Carla');
    await page.fill('#billing_last_name', 'Rossi');
    await page.selectOption('#billing_country', 'IT');
    await page.fill('#billing_address_1', 'Via Roma 1');
    await page.fill('#billing_postcode', '00100');
    await page.fill('#billing_city', 'Roma');
    await page.selectOption('#billing_state', 'RM');
    await page.fill('#billing_phone', '3331234567');
    await page.fill('#billing_email', email);
    // il riepilogo si ricarica via ajax e ridisegna la casella dei termini: si aspetta che finisca
    await page.locator('#billing_email').blur();
    await page.waitForLoadState('networkidle');
    await expect(page.locator('.blockUI')).toHaveCount(0);
    // WooCommerce ricorda in sessione la casella dell'ordine precedente: si imposta sempre
    await page.setChecked('#billing_privacy', box);
    if (o.terms === null) await expect(page.locator('#terms')).toHaveCount(0);
    else await page.setChecked('#terms', o.terms ?? true); // termini attivi: obbligatori
    await page.check(`input[name=payment_method][value=${o.pay ?? 'cod'}]`);
  }

  async function order(page: Page, email: string, box: boolean, expected = 1, o: Opts = {}) {
    return sending(async () => {
      await fill(page, email, box, o);
      await page.click('#place_order');
      await page.waitForURL(/order-received/, { timeout: 30_000 });
    }, expected);
  }

  // senza pagina Termini: nessuna casella dei Termini e nessun terms-field; poi si rimette com'era
  async function withoutTermsPage(request: APIRequestContext, run: () => Promise<void>) {
    const res = await controlPost(request, 'option', { name: 'woocommerce_terms_page_id', value: null });
    expect(res.ok()).toBeTruthy();
    const { before } = await res.json();
    try {
      await run();
    } finally {
      await controlPost(request, 'option', { name: 'woocommerce_terms_page_id', value: String(before) });
    }
  }

  test('switch Save spento: nessun consenso', async ({ page, request }) => {
    await expectSilentWhenOff(request, { ...FORM, fields: ['email'] }, (e, n) => order(page, e, false, n));
  });
  const data = (email: string) => [{ label: 'first_name', value: 'Carla' }, { label: 'email', value: email }];

  test('casella facoltativa spuntata collegata alla newsletter: newsletter dopo privacy e cookie, con uuid', async ({ page, request }) => {
    await setup(request, { newsletter: 'field:billing_privacy' });
    const email = uid('woo-si');
    await expectArchived(await order(page, email, true), { uuid: true, optin: 'accepted', features: [...ACK, 'newsletter'], shown: [...ACK, 'newsletter'], identifier: email, data: data(email) });
  });

  test('casella facoltativa visibile e non spuntata: newsletter mostrata e non accettata', async ({ page, request }) => {
    await setup(request, { newsletter: 'field:billing_privacy' });
    const email = uid('woo-no');
    await expectArchived(await order(page, email, false), { uuid: true, optin: 'accepted', features: ACK, shown: [...ACK, 'newsletter'], identifier: email, data: data(email) });
  });

  test('casella visibile e non spuntata = consenso NEGATO: nelle mostrate, non nelle accettate, e la riga salvata ha solo le accettate', async ({ page, request }) => {
    // marketing sulla casella dei Termini (spuntata), newsletter sulla casella facoltativa (non spuntata)
    await setup(request, { marketing: 'field:terms', newsletter: 'field:billing_privacy' });
    const email = uid('woo-negato');
    const sent = await order(page, email, false);
    const { body } = sent.bodies[0];
    expect(body.features_shown).toContain('newsletter');
    expect(body.consent_features).not.toContain('newsletter');
    expect(body.features_shown).toContain('marketing');
    expect(body.consent_features).toContain('marketing');
    const row = await expectArchived(sent, { uuid: true, optin: 'accepted', features: [...ACK, 'marketing'], shown: [...ACK, 'newsletter', 'marketing'], identifier: email, data: data(email) });
    expect(row.consent_features).not.toContain('newsletter');
  });

  test('Termini solo dalla casella dei termini: terms_and_conditions parte con field:terms', async ({ page, request }) => {
    await setup(request, { terms_and_conditions: 'field:terms' });
    const email = uid('woo-termini');
    await expectArchived(await order(page, email, false), { uuid: true, optin: 'accepted', features: [...ACK, 'terms_and_conditions'], shown: [...ACK, 'terms_and_conditions'], identifier: email, data: data(email) });
  });

  test('Termini solo dalla casella dei termini: con un\'altra casella (spuntata) terms_and_conditions non parte', async ({ page, request }) => {
    await setup(request, { terms_and_conditions: 'field:billing_privacy' });
    const email = uid('woo-termini-altra');
    const sent = await order(page, email, true);
    expect(sent.bodies[0].body.consent_features).not.toContain('terms_and_conditions');
    expect(sent.bodies[0].body.features_shown).not.toContain('terms_and_conditions');
    const [row] = await consentsOf(email);
    expect(row.consent_features).not.toContain('terms_and_conditions');
  });

  test('lista vuota (privacy e cookie sulla casella, non spuntata): consenso respinto con \'[]\', l\'ordine c\'è lo stesso', async ({ page, request }) => {
    await setup(request, { privacy_policy: 'field:billing_privacy', cookie_policy: 'field:billing_privacy' });
    const email = uid('woo-vuota');
    await expectArchived(await order(page, email, false), { uuid: true, optin: 'rejected', features: [], shown: ACK, identifier: email, data: data(email) });
  });

  test('senza pagina Termini, voci predefinite: parte la presa visione di privacy e cookie, senza Termini', async ({ page, request }) => {
    await setup(request);
    await withoutTermsPage(request, async () => {
      const email = uid('woo-solo-presa-visione');
      await expectArchived(await order(page, email, false, 1, { terms: null }), { uuid: true, optin: 'accepted', features: ACK, shown: ACK, identifier: email, data: data(email) });
    });
  });

  test('senza pagina Termini, nulla spuntato: presa visione accettata, newsletter mostrata e negata', async ({ page, request }) => {
    await setup(request, { newsletter: 'field:billing_privacy' });
    await withoutTermsPage(request, async () => {
      const email = uid('woo-senza-termini');
      await expectArchived(await order(page, email, false, 1, { terms: null }), { uuid: true, optin: 'accepted', features: ACK, shown: [...ACK, 'newsletter'], identifier: email, data: data(email) });
    });
  });

  test('ricaricando la pagina «ordine ricevuto» il consenso non parte di nuovo: una sola riga', async ({ page, request }) => {
    await setup(request);
    const email = uid('woo-ricarica');
    await order(page, email, false);
    const again = await sending(() => page.reload(), 0);
    expect(again.statuses).toEqual([]);
    await expect.poll(async () => (await consentsOf(email)).length).toBe(1);
  });

  test('pagamento rapido simulato (azione propria, non il modulo classico): ordine creato, nessun consenso', async ({ page, request }) => {
    await setup(request, { newsletter: 'field:billing_privacy' });
    const email = uid('woo-rapido');
    await fill(page, email, true);
    const sent = await sending(async () => {
      const result = await page.evaluate(async () => {
        const form = document.querySelector('form.checkout') as HTMLFormElement;
        const body = new URLSearchParams(new FormData(form) as unknown as Record<string, string>);
        const res = await fetch('/?wc-ajax=avacy_express', { method: 'POST', body });
        return res.json();
      });
      expect(result.result, JSON.stringify(result)).toBe('success'); // l'ordine c'è
    }, 0);
    expect(sent.statuses).toEqual([]);
    expect(sent.bodies).toEqual([]);
    expect(await consentsOf(email)).toEqual([]);
  });

  // Riserva: al clic nulla (canale non classico); la pagina di ringraziamento mette in coda, il cron invia
  test('riserva dopo un pagamento rapido simulato: una riga di presa visione con la spunta vera, voci mostrate non note; ricarica, nessuna riga in piu\'', async ({ page, request }) => {
    await setup(request, { newsletter: 'field:billing_privacy', terms_and_conditions: 'field:terms' });
    const email = uid('woo-riserva');
    await fill(page, email, true);
    let redirect = '';
    const atClick = await sending(async () => {
      const result = await page.evaluate(async () => {
        const form = document.querySelector('form.checkout') as HTMLFormElement;
        const body = new URLSearchParams(new FormData(form) as unknown as Record<string, string>);
        return (await fetch('/?wc-ajax=avacy_express', { method: 'POST', body })).json();
      });
      expect(result.result, JSON.stringify(result)).toBe('success');
      redirect = result.redirect;
      await page.goto(redirect);
    }, 0);
    expect(atClick.statuses).toEqual([]); // la pagina non aspetta l'archivio
    const sent = await sending(() => controlOk(request, 'woo-queue', {}));
    expect(sent.statuses).toEqual(['201']);
    const { body } = sent.bodies[0];
    expect(body.consent_features).toEqual([...ACK, 'newsletter']); // mai i Termini
    expect(body.features_shown).toBeUndefined();
    expect(body.uuid).toMatch(UUID_RE);
    await expect.poll(async () => (await consentsOf(email)).length).toBe(1);
    const [row] = await consentsOf(email);
    expect(row.optin).toBe('submit');
    expect(row.source).toBe('plugin');
    expect(row.consent_features).toEqual([...ACK, 'newsletter']);
    expect(row.features_shown ?? null).toBeNull();
    expect(row.uuid).toBe(body.uuid);
    expect(String(row.html_form)).toContain('order-confirmation');
    expect(String(row.html_form)).not.toContain('Carla');
    const again = await sending(async () => {
      await page.goto(redirect);
      await controlOk(request, 'woo-queue', {});
    }, 0);
    expect(again.statuses).toEqual([]);
    expect(await consentsOf(email)).toHaveLength(1);
  });

  // Riserva senza voci: privacy e cookie su una casella, nessuna spunta nota. Il SaaS accetta la lista vuota
  test('riserva senza voci (privacy e cookie su una casella non spuntata): il SaaS salva una riga con la lista vuota, non un rifiuto', async ({ page, request }) => {
    await setup(request, { privacy_policy: 'field:billing_privacy', cookie_policy: 'field:billing_privacy', terms_and_conditions: 'field:terms' });
    const email = uid('woo-riserva-vuota');
    await fill(page, email, false);
    await sending(async () => {
      const result = await page.evaluate(async () => {
        const form = document.querySelector('form.checkout') as HTMLFormElement;
        const body = new URLSearchParams(new FormData(form) as unknown as Record<string, string>);
        return (await fetch('/?wc-ajax=avacy_express', { method: 'POST', body })).json();
      });
      expect(result.result, JSON.stringify(result)).toBe('success');
      await page.goto(result.redirect);
    }, 0);
    const sent = await sending(() => controlOk(request, 'woo-queue', {}));
    expect(sent.statuses).toEqual(['201']);
    const { body } = sent.bodies[0];
    expect(body.consent_features).toBe('[]');
    expect(body.optin).toBe('accepted'); // mai «rejected»
    expect(body.features_shown).toBeUndefined();
    // il registro dei corpi non salva html_form: la prova si legge dalla riga salvata
    await expect.poll(async () => (await consentsOf(email)).length).toBe(1);
    const [row] = await consentsOf(email);
    expect(row.optin).toBe('submit');
    expect(row.consent_features).toEqual([]);
    expect(row.features_shown ?? null).toBeNull();
    expect(row.uuid).toBe(body.uuid);
    expect(String(row.html_form)).toContain('order-confirmation');
    expect(String(row.html_form)).toMatch(/data-avacy-order-created=\\?"\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ\\?"/);
  });

  // Il pagamento fallisce dopo la creazione dell'ordine: lo stesso ordine viene ripreso, con le stesse spunte
  test('ordine ripreso con le stesse spunte (pagamento fallito, secondo clic): una sola riga', async ({ page, request }) => {
    await setup(request, { newsletter: 'field:billing_privacy' });
    const email = uid('woo-ripreso');
    const first = await sending(async () => {
      await fill(page, email, true, { pay: 'avacy_fail' });
      await page.click('#place_order');
      await expect(page.getByText('Pagamento rifiutato dalla prova.').first()).toBeVisible();
    });
    expect(first.statuses).toEqual(['201']);
    await expect(page.locator('.blockUI')).toHaveCount(0);
    const second = await sending(async () => {
      await page.click('#place_order');
      await expect(page.getByText('Pagamento rifiutato dalla prova.').first()).toBeVisible();
      await page.waitForLoadState('networkidle');
    }, 0);
    expect(second.statuses).toEqual([]);
    expect(await consentsOf(email)).toHaveLength(1);
  });
});

// --- Avada Forms (simulata: hook veri, senza il suo codice) ------------------------------------
test.describe('Avada Forms (simulata)', () => {
  const setup = (request: APIRequestContext, features: Record<string, string> = {}, fields = ['your_name', 'newsletter']) =>
    setupForm(request, { type: 'Avada Forms', id: ids.avada, ident: 'your_email', fields, features });
  const submit = (request: APIRequestContext, payload: Record<string, unknown>, expected = 1) =>
    sending(() => controlOk(request, 'avada', payload), expected);

  test('switch Save spento: nessun consenso', async ({ request }) => {
    await expectSilentWhenOff(request, { type: 'Avada Forms', id: ids.avada, ident: 'your_email', fields: ['your_name'] },
      (e, n) => submit(request, { data: { your_name: 'Dario', your_email: e } }, n));
  });

  test('casella spuntata: newsletter dopo privacy e cookie', async ({ request }) => {
    await setup(request, { newsletter: 'field:newsletter' });
    const email = uid('avada-si');
    await expectArchived(await submit(request, { data: { your_name: 'Dario', your_email: email, newsletter: 'Si', privacy: '1' } }),
      { optin: 'accepted', features: [...ACK, 'newsletter'], shown: [...ACK, 'newsletter'], identifier: email, data: [{ label: 'your_name', value: 'Dario' }, { label: 'newsletter', value: 'Si' }] });
  });

  test('casella non spuntata (non inviata): solo presa visione, il dato parte vuoto', async ({ request }) => {
    await setup(request, { newsletter: 'field:newsletter' });
    const email = uid('avada-no');
    await expectArchived(await submit(request, { data: { your_name: 'Dario', your_email: email, privacy: '1' } }),
      { optin: 'accepted', features: ACK, shown: [...ACK, 'newsletter'], identifier: email, data: [{ label: 'your_name', value: 'Dario' }, { label: 'newsletter', value: '' }] });
  });

  test('casella nascosta dalla logica condizionale: né accettata né mostrata («non chiesta») né dato, anche se ha un valore', async ({ request }) => {
    await setup(request, { newsletter: 'field:newsletter' });
    const email = uid('avada-nascosta');
    await expectArchived(await submit(request, { data: { your_name: 'Dario', your_email: email, newsletter: 'Si', privacy: '1' }, hidden: ['newsletter'] }),
      { optin: 'accepted', features: ACK, shown: ACK, identifier: email, data: [{ label: 'your_name', value: 'Dario' }] });
  });

  test('lista vuota (privacy e cookie sulla casella, non spuntata): consenso respinto, salvato con lista vuota', async ({ request }) => {
    await setup(request, { privacy_policy: 'field:privacy', cookie_policy: 'field:privacy' });
    const email = uid('avada-vuota');
    await expectArchived(await submit(request, { data: { your_name: 'Dario', your_email: email } }),
      { optin: 'rejected', features: [], shown: ['privacy_policy', 'cookie_policy'], identifier: email, data: [{ label: 'your_name', value: 'Dario' }, { label: 'newsletter', value: '' }] });
  });

  test('voce su «nessun campo» (newsletter spuntata): né accettata né mostrata', async ({ request }) => {
    await setup(request, { newsletter: 'none' });
    const email = uid('avada-nessuno');
    await expectArchived(await submit(request, { data: { your_name: 'Dario', your_email: email, newsletter: 'Si', privacy: '1' } }),
      { optin: 'accepted', features: ACK, shown: ACK, identifier: email, data: [{ label: 'your_name', value: 'Dario' }, { label: 'newsletter', value: 'Si' }] });
  });

  test('casella collegata che non è nel form: né accettata né mostrata', async ({ request }) => {
    await setup(request, { newsletter: 'field:assente' });
    const email = uid('avada-assente');
    await expectArchived(await submit(request, { data: { your_name: 'Dario', your_email: email } }),
      { optin: 'accepted', features: ACK, shown: ACK, identifier: email, data: [{ label: 'your_name', value: 'Dario' }, { label: 'newsletter', value: '' }] });
  });

  test('Avada risponde errore (Builder 3.11.6 o più): nessun consenso', async ({ request }) => {
    await setup(request);
    const email = uid('avada-errore');
    const sent = await submit(request, { data: { your_name: 'Dario', your_email: email }, status: 'error' }, 0);
    expect(sent.statuses).toEqual([]);
    expect(await consentsOf(email)).toEqual([]);
  });

  // Comportamento di oggi: prima della 3.11.6 Avada non dà l'esito, il consenso parte subito.
  test('Builder prima della 3.11.6: il consenso parte anche se poi il form fallisce', async ({ request }) => {
    await setup(request);
    const email = uid('avada-vecchio');
    await expectArchived(await submit(request, { data: { your_name: 'Dario', your_email: email }, status: 'error', version: '3.4.1' }),
      { optin: 'accepted', features: ACK, shown: ACK, identifier: email, data: [{ label: 'your_name', value: 'Dario' }, { label: 'newsletter', value: '' }] });
  });
});

// --- Elementor Pro Forms (simulato: hook vero, record ridotto) ---------------------------------
test.describe('Elementor Forms (simulato)', () => {
  const setup = (request: APIRequestContext, features: Record<string, string> = {}) =>
    setupForm(request, { type: 'Elementor Forms', id: ids.elementor, ident: 'email', fields: ['email', 'name'], features });
  // news: null = la casella non è nel record
  const submit = (request: APIRequestContext, email: string, news: string | null, expected = 1) =>
    sending(() => controlOk(request, 'elementor', { fields: {
      name: { type: 'text', value: 'Elena' }, email: { type: 'email', value: email },
      ...(news === null ? {} : { news: { type: 'acceptance', value: news } }),
    } }), expected);

  test('switch Save spento: nessun consenso', async ({ request }) => {
    await expectSilentWhenOff(request, { type: 'Elementor Forms', id: ids.elementor, ident: 'email', fields: ['email'] }, (e, n) => submit(request, e, '', n));
  });
  const data = (email: string) => [{ label: 'email', value: email }, { label: 'name', value: 'Elena' }];

  test('acceptance spuntata: newsletter dopo privacy e cookie', async ({ request }) => {
    await setup(request, { newsletter: 'field:news' });
    const email = uid('el-si');
    await expectArchived(await submit(request, email, 'on'), { optin: 'accepted', features: [...ACK, 'newsletter'], shown: [...ACK, 'newsletter'], identifier: email, data: data(email) });
  });

  test('acceptance visibile non spuntata: mostrata, non accettata', async ({ request }) => {
    await setup(request, { newsletter: 'field:news' });
    const email = uid('el-no');
    await expectArchived(await submit(request, email, ''), { optin: 'accepted', features: ACK, shown: [...ACK, 'newsletter'], identifier: email, data: data(email) });
  });

  test('lista vuota (privacy e cookie sulla casella, non spuntata): consenso respinto, salvato con lista vuota', async ({ request }) => {
    await setup(request, { privacy_policy: 'field:news', cookie_policy: 'field:news' });
    const email = uid('el-vuota');
    await expectArchived(await submit(request, email, ''), { optin: 'rejected', features: [], shown: ACK, identifier: email, data: data(email) });
  });

  test('voce collegata a una casella che non è nel record: non mostrata', async ({ request }) => {
    await setup(request, { newsletter: 'field:news' });
    const email = uid('el-assente');
    await expectArchived(await submit(request, email, null), { optin: 'accepted', features: ACK, shown: ACK, identifier: email, data: data(email) });
  });

  test('voce su «nessun campo»: né accettata né mostrata', async ({ request }) => {
    await setup(request, { newsletter: 'none' });
    const email = uid('el-nessuno');
    await expectArchived(await submit(request, email, 'on'), { optin: 'accepted', features: ACK, shown: ACK, identifier: email, data: data(email) });
  });
});

// --- Contact Form 7: il caso che mancava ---------------------------------------------------
test('Contact Form 7, lista vuota (privacy e cookie sulla newsletter, non spuntata): consenso respinto, salvato con lista vuota', async ({ page, request }) => {
  await setupForm(request, { type: 'Contact Form 7', id: forms['cf7-saas-local'], ident: 'your_email', fields: ['your_name'], features: { privacy_policy: 'field:newsletter', cookie_policy: 'field:newsletter' } });
  const email = uid('cf7-vuota');
  const raw = await submitCf7(page, 'cf7-saas-local', { your_name: 'Franco', your_email: email }, ['privacy']);
  const sent: Sent = { statuses: raw.statuses, bodies: raw.bodies.map((b) => ({ keys: b.keys, body: decodeBody(b.encoded) })) };
  const row = await expectArchived(sent, { optin: 'rejected', features: [], shown: ACK, identifier: email, data: [{ label: 'your_name', value: 'Franco' }] });
  // nella colonna c'è proprio la lista vuota, non NULL: la lettura API li mostrerebbe uguali
  const column = tinker(`tenancy()->initialize('${env('SAAS_TENANT')}'); echo json_encode(App\\Consent::where('uuid', '${row.uuid}')->first()->getRawOriginal('consent_features'));`);
  expect(column).toBe('"[]"');
});

// Contact Form 7: voci mostrate. Il form ha la casella «newsletter» (acceptance facoltativo), sempre nel form.
async function cf7Shown(page: Page, request: APIRequestContext, features: Record<string, string>, ticks: string[], tag: string, want: Pick<Want, 'features' | 'shown'>) {
  await setupForm(request, { type: 'Contact Form 7', id: forms['cf7-saas-local'], ident: 'your_email', fields: ['your_name'], features });
  const email = uid(tag);
  const raw = await submitCf7(page, 'cf7-saas-local', { your_name: 'Franco', your_email: email }, ticks);
  const sent: Sent = { statuses: raw.statuses, bodies: raw.bodies.map((b) => ({ keys: b.keys, body: decodeBody(b.encoded) })) };
  await expectArchived(sent, { optin: 'accepted', ...want, identifier: email, data: [{ label: 'your_name', value: 'Franco' }] });
}

test('Contact Form 7, casella spuntata: voce accettata e mostrata', async ({ page, request }) => {
  await cf7Shown(page, request, { newsletter: 'field:newsletter' }, ['privacy', 'newsletter'], 'cf7-spuntata',
    { features: [...ACK, 'newsletter'], shown: [...ACK, 'newsletter'] });
});

test('Contact Form 7, casella visibile non spuntata: voce mostrata, non accettata', async ({ page, request }) => {
  await cf7Shown(page, request, { newsletter: 'field:newsletter' }, ['privacy'], 'cf7-visibile',
    { features: ACK, shown: [...ACK, 'newsletter'] });
});

test('Contact Form 7, voce su «nessun campo»: né accettata né mostrata', async ({ page, request }) => {
  await cf7Shown(page, request, { newsletter: 'none' }, ['privacy', 'newsletter'], 'cf7-nessuno',
    { features: ACK, shown: ACK });
});
