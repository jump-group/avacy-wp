import { test, expect, Page, APIRequestContext } from '@playwright/test';
import {
  env, guardBrowser, wpState, tinker, controlOk, setupForm, sending, consentsOf, submitCf7, decodeBody, adminPage, saveDashboard, Sent, postConsent,
} from './support/helpers';
import { resolve } from 'node:path';
import { randomUUID } from 'node:crypto';
import { LOG_DIR } from './support/local-only';

/**
 * «Collega ai webhook»: il plugin legge il piano dalla validazione della chiave, la spunta del pannello
 * fa partire send_to_webhooks e il SaaS collega il consenso a «Invia a…» (nasce il messaggio).
 * Serve il SaaS con features e send_to_webhooks (ramo feature/consent-webhooks--send-to-webhooks).
 * L'indirizzo «Invia a…» è in pausa: il messaggio nasce e resta in attesa, nessuna chiamata parte.
 * Gira dopo saas-integrations.spec.ts (ordine alfabetico): crea la sua Access Key e collega il sito.
 */

test.describe.configure({ mode: 'serial' });

let ids: Record<string, any> = {};
let cf7 = 0;
let endpoint = 0;
let accessKey = '';
const uid = (tag: string) => `${tag}-${Date.now()}-${Math.floor(Math.random() * 1e4)}@example.com`;
const tenant = () => env('SAAS_TENANT');

// il piano del team sul database locale: archivio, webhook nel piano e interruttore del team (di default come il piano)
function plan(o: { archive: boolean; webhooks: boolean; flag?: boolean }) {
  const flag = o.flag ?? o.webhooks;
  const out = tinker(`$t=App\\Tenant::find('${tenant()}'); $b=$t->bundle_limits; $b['features']['consent_solution']=${o.archive}; $b['features']['webhooks']=${o.webhooks}; $t->bundle_limits=$b; $t->setAttribute('webhooks_enabled', ${flag}); $t->save(); echo 'ok';`);
  expect(out).toBe('ok');
}

// la riga salvata dal SaaS: collegata o no, e i messaggi «Invia a…» nati per lei
function linkOf(uuid: string): { linked: boolean; events: string[] } {
  return JSON.parse(tinker(`tenancy()->initialize('${tenant()}'); $c=App\\Consent::where('uuid','${uuid}')->orderByDesc('id')->first(); echo json_encode(['linked'=>(bool)$c->webhooks_linked,'events'=>App\\WebhookMessage::where('endpoint_id',${endpoint})->where('consent_uuid','${uuid}')->pluck('event')->all()]);`));
}

async function rowOf(identifier: string) {
  await expect.poll(async () => (await consentsOf(identifier)).length).toBe(1);
  return (await consentsOf(identifier))[0];
}

// un solo POST 201; il campo c'è (valore '1') o manca del tutto
async function expectSent(sent: Sent, identifier: string, withField: boolean) {
  expect(sent.statuses).toEqual(['201']);
  const { keys, body } = sent.bodies[0];
  expect(keys.includes('send_to_webhooks')).toBe(withField);
  if (withField) expect(body.send_to_webhooks).toBe('1');
  return linkOf((await rowOf(identifier)).uuid);
}

async function submitCf7Form(page: Page, email: string): Promise<Sent> {
  const raw = await submitCf7(page, 'cf7-saas-local', { your_name: 'Franco', your_email: email }, ['privacy']);
  return { statuses: raw.statuses, bodies: raw.bodies.map((b) => ({ keys: b.keys, body: decodeBody(b.encoded) })) };
}

const setupCf7 = (request: APIRequestContext, webhooks?: boolean) =>
  setupForm(request, { type: 'Contact Form 7', id: cf7, ident: 'your_email', fields: ['your_name'], webhooks });

async function save(page: Page) {
  const button = page.locator('sl-button.Submit--Global');
  await expect.poll(() => button.evaluate((el) => el.hasAttribute('disabled'))).toBe(false);
  await saveDashboard(page);
}

async function panel(page: Page) {
  await adminPage(page);
  await page.locator('sl-tab:has-text("Consent Archive")').click();
  const group = page.locator(`#avacy-form-contact_form_7_${cf7}`);
  await expect(group).toBeVisible();
  return { group, box: group.locator('sl-checkbox.AvacyWebhooks__Checkbox'), note: group.locator('.AvacyWebhooks__Note') };
}
// la riga del form, per il rapporto: guard-log/webhooks-<nome>.png
const shot = (target: any, name: string) => target.screenshot({ path: resolve(LOG_DIR, `webhooks-${name}.png`) });
const flags = (box: any) => box.evaluate((el: any) => ({ checked: el.checked, disabled: el.disabled }));

test.beforeAll(async ({ request }) => {
  const s = await wpState(request);
  ids = s.integrations;
  cf7 = s.forms['cf7-saas-local'];
  expect(cf7).toBeGreaterThan(0);
  const ws = env('SAAS_WEBSPACE_ID');
  const key = tinker(`tenancy()->initialize('${tenant()}'); $w=App\\WebSpace::find(${ws}); echo $w->createToken('webhooks', ['domains_groups:${ws}'])->plainTextToken;`);
  expect(key).toMatch(/^\d+\|/);
  accessKey = key;
  await controlOk(request, 'credentials', { webspaceKey: `${tenant()}|${env('SAAS_WEBSPACE_UUID')}`, webspaceId: ws, apiToken: key });
  // un indirizzo «Invia a…» in pausa: i messaggi nascono e restano in attesa, nessuna consegna
  endpoint = Number(tinker(`tenancy()->initialize('${tenant()}'); echo App\\WebhookEndpoint::create(['webspace_id'=>${ws},'name'=>'prova plugin','url'=>'https://hooks.example.invalid/avacy','status'=>'paused','paused_at'=>now()])->id;`));
  expect(endpoint).toBeGreaterThan(0);
  // i form lasciati accesi dagli altri file (senza dati, o con un identificativo che il menu non ha) spengono Salva:
  // si spengono qui, le prove sulle integrazioni li riaccendono
  const off = { ident: '', fields: [], enabled: false };
  await setupForm(request, { type: 'Contact Form 7', id: s.forms['cf7-solo-email'], ...off });
  await setupForm(request, { type: 'HTML Forms', id: ids.html_forms, ...off });
  await setupForm(request, { type: 'WP Forms', id: ids.wpforms, ...off });
  await setupForm(request, { type: 'Avada Forms', id: ids.avada, ...off });
  await setupForm(request, { type: 'WooCommerce Checkout Form', id: '', ...off });
});

test.afterAll(() => {
  plan({ archive: true, webhooks: false });
});

test.beforeEach(async ({ context }) => {
  await guardBrowser(context);
});

test('interruttore spento: webhooks assente, spunta nascosta, il salvataggio non la tocca e il parametro parte', async ({ page, request }) => {
  plan({ archive: true, webhooks: true, flag: false });
  await setupCf7(request, true);
  const { group, box, note } = await panel(page);
  expect((await wpState(request)).saasFeatures).toEqual({ consent_archive: true });
  await expect(box).toHaveCount(0);
  await expect(note).toHaveCount(0);
  await expect(group.locator('.AvacyWebhooks, .AvacyWebhooks__Editable')).toHaveCount(0);
  await shot(page.locator(`#avacy-form-contact_form_7_${cf7} tr.AvacyForms__Row`), 'interruttore-spento');
  const field = page.locator(`sl-checkbox[name=avacy_form_field_wpcf7_${cf7}_your_name]`);
  await field.click();
  await field.click();
  await save(page);
  await panel(page);
  // il valore salvato resta: il plugin manda il campo, il SaaS collega la riga, nessun messaggio a interruttore spento
  const email = uid('wh-spento');
  const link = await expectSent(await sending(() => submitCf7Form(page, email)), email, true);
  expect(link).toEqual({ linked: true, events: [] });
});

test('piano senza webhook: features letto, spunta salvata visibile e disattivata, il salvataggio non la tocca', async ({ page, request }) => {
  plan({ archive: true, webhooks: false, flag: true });
  await setupCf7(request, true);
  const { box, note } = await panel(page);
  expect((await wpState(request)).saasFeatures).toEqual({ consent_archive: true, webhooks: false });
  expect(await flags(box)).toEqual({ checked: true, disabled: true });
  await expect(note).toHaveText('Available with webhooks active in your plan');
  await shot(page.locator(`#avacy-form-contact_form_7_${cf7} tr.AvacyForms__Row`), 'piano-senza-webhook');
  await expect(page.locator('.notice-error', { hasText: 'consent archive is not included' })).toHaveCount(0);
  // Salva si accende solo dopo un cambio: un campo dati tolto e rimesso, nulla cambia davvero
  const field = page.locator(`sl-checkbox[name=avacy_form_field_wpcf7_${cf7}_your_name]`);
  await field.click();
  await field.click();
  await save(page);
  const again = await panel(page);
  expect(await flags(again.box)).toEqual({ checked: true, disabled: true });
  // il plugin manda il campo lo stesso: il SaaS collega la riga ma non crea messaggi
  const email = uid('wh-piano-no');
  const link = await expectSent(await sending(() => submitCf7Form(page, email)), email, true);
  expect(link).toEqual({ linked: true, events: [] });
});

test('archivio fuori piano: avviso rosso nella pagina Avacy, nient\'altro cambia', async ({ page, request }) => {
  plan({ archive: false, webhooks: false, flag: true });
  await adminPage(page);
  const notice = page.locator('.notice-error', { hasText: 'Avacy: the consent archive is not included in your plan. Form consents are not saved.' });
  await expect(notice).toBeVisible();
  await shot(notice, 'archivio-fuori-piano');
  expect((await wpState(request)).saasFeatures).toEqual({ consent_archive: false, webhooks: false });
  plan({ archive: true, webhooks: false, flag: true });
  await adminPage(page);
  await expect(page.locator('.notice-error', { hasText: 'consent archive is not included' })).toHaveCount(0);
});

test('piano con webhook: spunta dal pannello, consenso con il parametro, collegato, nasce il messaggio', async ({ page, request }) => {
  plan({ archive: true, webhooks: true });
  await setupCf7(request);
  let { box, note } = await panel(page);
  expect((await wpState(request)).saasFeatures).toEqual({ consent_archive: true, webhooks: true });
  expect(await flags(box)).toEqual({ checked: false, disabled: false });
  await expect(note).toHaveCount(0);
  await box.click();
  await save(page);
  ({ box } = await panel(page));
  expect(await flags(box)).toEqual({ checked: true, disabled: false });
  await shot(page.locator(`#avacy-form-contact_form_7_${cf7} tr.AvacyForms__Row`), 'spunta-accesa');
  const email = uid('wh-si');
  expect(await expectSent(await sending(() => submitCf7Form(page, email)), email, true)).toEqual({ linked: true, events: ['consent.created'] });
});

test('spunta tolta dal pannello: solo archivio, nessun messaggio', async ({ page }) => {
  let { box } = await panel(page);
  expect(await flags(box)).toEqual({ checked: true, disabled: false });
  await box.click();
  await save(page);
  ({ box } = await panel(page));
  expect(await flags(box)).toEqual({ checked: false, disabled: false });
  const email = uid('wh-no');
  expect(await expectSent(await sending(() => submitCf7Form(page, email)), email, false)).toEqual({ linked: false, events: [] });
});

test('switch dell\'archivio spento: la spunta si disattiva subito, riacceso si riattiva', async ({ page, request }) => {
  await setupCf7(request, true);
  const { group, box } = await panel(page);
  const sw = group.locator('sl-switch');
  await sw.click();
  await expect.poll(() => flags(box)).toEqual({ checked: true, disabled: true });
  await shot(group.locator('tr.AvacyForms__Row'), 'archivio-spento');
  await sw.click();
  await expect.poll(() => flags(box)).toEqual({ checked: true, disabled: false });
});

// il payload dei messaggi «Invia a…» di una catena, dal più vecchio
function payloadsOf(uuid: string): { event: string; consent: Record<string, any> }[] {
  return JSON.parse(tinker(`tenancy()->initialize('${tenant()}'); echo json_encode(App\\WebhookMessage::where('endpoint_id',${endpoint})->where('consent_uuid','${uuid}')->orderBy('id')->pluck('payload')->map(fn($p)=>json_decode($p,true))->all());`));
}

// Il plugin non rimanda mai lo stesso uuid con voci diverse: questi casi passano dalla v4 con la chiave del sito
test('catena non collegata sul SaaS: rimozione col parametro solo archivio, strada B solo le voci aggiunte', async () => {
  plan({ archive: true, webhooks: true });
  const shown = ['privacy_policy', 'newsletter', 'marketing'];
  const chain = () => {
    const uuid = randomUUID();
    const identifier = uid('wh-catena');
    return (o: Record<string, unknown>) => postConsent(accessKey, {
      consent_type: 'form', ip_address: '203.0.113.10', identifier, uuid, features_shown: shown,
      consent_data: [{ label: 'email', value: identifier }], ...o,
    }).then((status) => ({ status, uuid }));
  };

  // solo la rimozione, col parametro: segue la catena (non collegata), nessun messaggio
  const removal = chain();
  expect((await removal({ consent_features: ['privacy_policy', 'newsletter'] })).status).toBe(201);
  const r = await removal({ consent_features: ['privacy_policy'], send_to_webhooks: true });
  expect(r.status).toBe(201);
  expect(linkOf(r.uuid)).toEqual({ linked: false, events: [] });

  // strada B: toglie newsletter e aggiunge marketing col parametro
  const mixed = chain();
  expect((await mixed({ consent_features: ['privacy_policy', 'newsletter'] })).status).toBe(201);
  const m = await mixed({ consent_features: ['privacy_policy', 'marketing'], send_to_webhooks: true });
  expect(m.status).toBe(201);
  expect(linkOf(m.uuid)).toEqual({ linked: true, events: ['consent.created'] });
  const { consent } = payloadsOf(m.uuid)[0];
  expect(consent.changed_features).toEqual(['marketing']);
  expect(consent.features).toEqual({ privacy_policy: 'accepted', marketing: 'accepted' });
  expect(consent.features_complete).toBe(false);
  // da qui la catena è collegata: togliere marketing senza parametro parte come revoca
  expect((await mixed({ consent_features: ['privacy_policy'] })).status).toBe(201);
  expect(linkOf(m.uuid)).toEqual({ linked: true, events: ['consent.created', 'consent.revoked'] });
});

test.describe('le altre integrazioni con la spunta accesa', () => {
  test.beforeAll(() => plan({ archive: true, webhooks: true }));

  test('HTML Forms', async ({ page, request }) => {
    await setupForm(request, { type: 'HTML Forms', id: ids.html_forms, ident: 'email', fields: ['email'], webhooks: true });
    const email = uid('wh-hf');
    const sent = await sending(async () => {
      await page.goto('/hf-saas/');
      await page.fill('form.hf-form input[name=EMAIL]', email);
      await page.fill('form.hf-form input[name=NOME]', 'Anna');
      await page.click('form.hf-form input[type=submit]');
      await expect(page.locator('form.hf-form .hf-message-success')).toBeVisible();
    });
    expect(await expectSent(sent, email, true)).toEqual({ linked: true, events: ['consent.created'] });
  });

  test('WPForms', async ({ page, request }) => {
    await setupForm(request, { type: 'WP Forms', id: ids.wpforms, ident: 'email', fields: ['email'], webhooks: true });
    const email = uid('wh-wpf');
    const sent = await sending(async () => {
      await page.goto('/wpf-saas/');
      await page.fill('input[name="wpforms[fields][1]"]', email);
      await page.fill('input[name="wpforms[fields][2]"]', 'Bruno');
      await page.check('input[name="wpforms[fields][4][]"]');
      await Promise.all([page.waitForLoadState('load'), page.click('form.wpforms-form button[type=submit]')]);
      await expect(page.locator('.wpforms-confirmation-container-full')).toBeVisible();
    });
    expect(await expectSent(sent, email, true)).toEqual({ linked: true, events: ['consent.created'] });
  });

  test('Avada Forms (simulata)', async ({ request }) => {
    await setupForm(request, { type: 'Avada Forms', id: ids.avada, ident: 'your_email', fields: ['your_name'], webhooks: true });
    const email = uid('wh-avada');
    const sent = await sending(() => controlOk(request, 'avada', { data: { your_name: 'Dario', your_email: email } }));
    expect(await expectSent(sent, email, true)).toEqual({ linked: true, events: ['consent.created'] });
  });

  const elementor = (request: APIRequestContext, email: string, post?: number, expected = 1) =>
    sending(() => controlOk(request, 'elementor', { fields: { name: { type: 'text', value: 'Elena' }, email: { type: 'email', value: email } }, ...(post ? { post } : {}) }), expected);

  test('Elementor (simulato), istanza salvata: legge la spunta dell\'istanza', async ({ request }) => {
    const instance = `77_${ids.elementor}`;
    await setupForm(request, { type: 'Elementor Forms', id: instance, ident: 'email', fields: ['email'], webhooks: true });
    // la chiave vecchia accesa, senza spunta: l'istanza salvata non la guarda
    await setupForm(request, { type: 'Elementor Forms', id: ids.elementor, ident: 'email', fields: ['email'] });
    const email = uid('wh-el-istanza');
    expect(await expectSent(await elementor(request, email, 77), email, true)).toEqual({ linked: true, events: ['consent.created'] });
  });

  test('Elementor (simulato), chiave vecchia: mai la spunta, nessun parametro', async ({ request }) => {
    await setupForm(request, { type: 'Elementor Forms', id: ids.elementor, ident: 'email', fields: ['email'] });
    const email = uid('wh-el-vecchia');
    expect(await expectSent(await elementor(request, email), email, false)).toEqual({ linked: false, events: [] });
  });

  test('WooCommerce checkout classico: parametro al clic, prima di uuid', async ({ page, request }) => {
    await setupForm(request, { type: 'WooCommerce Checkout Form', id: '', ident: 'email', fields: ['email'], webhooks: true });
    const email = uid('wh-woo');
    const sent = await sending(async () => {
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
      await page.locator('#billing_email').blur();
      await page.waitForLoadState('networkidle');
      await expect(page.locator('.blockUI')).toHaveCount(0);
      await page.setChecked('#billing_privacy', false);
      await page.setChecked('#terms', true);
      await page.check('input[name=payment_method][value=cod]');
      await page.click('#place_order');
      await page.waitForURL(/order-received/, { timeout: 30_000 });
    });
    expect(sent.bodies[0].keys.slice(-2)).toEqual(['send_to_webhooks', 'uuid']);
    expect(await expectSent(sent, email, true)).toEqual({ linked: true, events: ['consent.created'] });
  });
});
