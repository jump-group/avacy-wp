import { test, expect, APIRequestContext } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { resolve } from 'node:path';
import { env, guardBrowser, adminPage, control, controlOk, lines, tinker } from './support/helpers';

/**
 * Versione del plugin → SaaS: la chiamata in background dopo un aggiornamento e gli header
 * sulle chiamate a /wp/validate. Con SAAS_EXPECT_OLD_SAAS=1 il SaaS e' quello di prima
 * (senza le colonne): niente deve rompersi e il plugin non deve chiamare di piu'.
 */

const OLD_SAAS = process.env.SAAS_EXPECT_OLD_SAAS === '1';
const ROOT = resolve(__dirname, '../../../..');
const WS = () => env('SAAS_WEBSPACE_ID');
const T = () => env('SAAS_TENANT');

type Call = { url: string; status: string; version: string | null; site: string | null; cron: boolean };
const calls = (): Call[] => lines('validate.log').map((l) => JSON.parse(l.split('\t')[1]));

async function pv(request: APIRequestContext, query = 'do=state') {
  const res = await control(request, `plugin-version?${query}`);
  expect(res.ok()).toBeTruthy();
  return res.json();
}

// la colonna sul SaaS locale, letta con tinker (null se la colonna non c'e')
const stored = () => JSON.parse(tinker(`tenancy()->initialize('${T()}'); $s=Illuminate\\Support\\Facades\\Schema::hasColumn('domains_groups','wp_plugin_version'); $r=DB::table('domains_groups')->where('id',${WS()})->first(); echo json_encode(['column'=>$s,'version'=>$s?$r->wp_plugin_version:null,'seenAt'=>$s?$r->wp_plugin_version_seen_at:null]);`));

// stop/start del container del SaaS del nostro progetto (avacy-plugin-saas): mai altri stack
const api = (action: 'stop' | 'start') =>
  execFileSync('docker', ['compose', '-p', env('COMPOSE_PROJECT'), '-f', `${ROOT}/docker-compose.e2e.yml`, action, 'api-e2e'], { stdio: 'ignore' });

// una visita qualsiasi: su init il plugin confronta la versione e pianifica l'invio
const visit = async (request: APIRequestContext) => expect((await request.get('/')).status()).toBe(200);

// l'invio dopo l'aggiornamento: visita, poi l'evento eseguito come da wp-cron.php (se Playground non l'ha gia' fatto)
async function afterUpdate(request: APIRequestContext) {
  await pv(request, 'do=updated');
  const before = calls().length;
  await visit(request);
  await pv(request, 'do=run');
  await expect.poll(() => calls().length - before).toBeGreaterThanOrEqual(1);
  return calls().slice(before);
}

test.describe.configure({ mode: 'serial' });

test.describe('Versione del plugin verso il SaaS', () => {
  test.beforeAll(async ({ request }) => {
    // sito collegato con una Access Key fresca, come saas-integrations
    const key = tinker(`tenancy()->initialize('${T()}'); $w=App\\WebSpace::find(${WS()}); echo $w->createToken('plugin-version', ['domains_groups:${WS()}'])->plainTextToken;`);
    expect(key).toMatch(/^\d+\|/);
    await controlOk(request, 'credentials', { webspaceKey: `${T()}|${env('SAAS_WEBSPACE_UUID')}`, webspaceId: WS(), apiToken: key });
    tinker(`tenancy()->initialize('${T()}'); App\\Domains::where('domains_group_id',${WS()})->where('url','like','%127.0.0.1%')->delete(); echo 'ok';`);
    expect(stored().column).toBe(!OLD_SAAS);
  });

  test.beforeEach(async ({ context }) => {
    await guardBrowser(context);
  });

  test.afterAll(async () => {
    api('start');
    tinker(`tenancy()->initialize('${T()}'); App\\Domains::where('domains_group_id',${WS()})->where('url','like','%127.0.0.1%')->delete(); echo 'ok';`);
  });

  test('b. host del sito non tra i domini dello spazio web: nessuna scrittura', async ({ request }) => {
    const sent = await afterUpdate(request);
    const state = await pv(request);

    expect(sent).toHaveLength(1);
    expect(sent[0].url).toMatch(new RegExp(`/wp/validate/${T()}/${env('SAAS_WEBSPACE_UUID')}$`)); // la rotta pubblica
    expect(sent[0].status).toBe('200');
    expect(sent[0].version).toBe(state.current);
    expect(sent[0].site).toBe(state.homeUrl);
    expect(state.sent).toBe(state.current); // il SaaS ha risposto: giro chiuso
    expect(state.nextIn).toBeNull();
    expect(stored().version).toBeNull();
  });

  test('a. dopo un aggiornamento la versione arriva sullo spazio web giusto, con una sola chiamata', async ({ request }) => {
    tinker(`tenancy()->initialize('${T()}'); App\\Domains::create(['domains_group_id'=>${WS()},'url'=>'http://127.0.0.1']); echo 'ok';`);

    const sent = await afterUpdate(request);
    const state = await pv(request);

    expect(sent).toHaveLength(1);
    expect(sent[0].status).toBe('200');
    expect(state.sent).toBe(state.current);
    const row = stored();
    if (OLD_SAAS) {
      expect(row.column).toBe(false); // SaaS vecchio: niente colonne, niente scritture, risposta 200 come sempre
    } else {
      expect(row.version).toBe(state.current);
      expect(row.seenAt).not.toBeNull();
    }
  });

  test('nessuna chiamata in piu\': versione gia\' inviata, visite e cron non chiamano il SaaS', async ({ request }) => {
    const before = calls().length;
    for (let i = 0; i < 5; i++) await visit(request);
    const ran = (await pv(request, 'do=run&all=1')).ran;

    expect(ran).toBe(0);
    expect(calls().length - before).toBe(0);
  });

  test('le chiamate esistenti portano la versione: apertura della pagina Avacy', async ({ page, request }) => {
    await adminPage(page); // login: l'apertura misurata e' quella dopo
    const before = calls().length;
    await page.goto('/wp-admin/admin.php?page=avacy-plugin-settings');
    await page.waitForSelector('.wrap:not(.hide)');

    const opened = calls().slice(before);
    // la rotta pubblica e quella con la chiave, come prima: nessuna chiamata nuova
    expect(opened.map((c) => c.url.split('/').length)).toEqual([7, 8]);
    for (const c of opened) {
      expect(c.status).toBe('200');
      expect(c.version).toBe((await pv(request)).current);
      expect(c.site).toBe((await pv(request)).homeUrl);
    }
  });

  test('c. SaaS spento: il plugin riprova piu\' tardi e niente si rompe', async ({ page, request }) => {
    api('stop');
    try {
      const sent = await afterUpdate(request);
      const state = await pv(request);

      expect(sent).toHaveLength(1);
      expect(sent[0].status).not.toBe('200');
      expect(state.sent).toBe('1.0.0'); // non segnata come inviata
      expect(state.nextIn).toBeGreaterThan(2.9 * 3600); // nuovo tentativo fra circa 3 ore
      expect(state.nextIn).toBeLessThanOrEqual(3 * 3600);

      // il sito e la pagina Avacy funzionano, le credenziali restano
      await visit(request);
      await adminPage(page);
      expect((await pv(request)).webspaceKey).toBe(`${T()}|${env('SAAS_WEBSPACE_UUID')}`);
    } finally {
      api('start');
    }

    // SaaS di nuovo su: il nuovo tentativo (anticipato dal test) chiude il giro
    let retry: Call[] = [];
    await expect.poll(async () => {
      const before = calls().length;
      await pv(request, 'do=run&all=1');
      retry = calls().slice(before);
      return retry.map((c) => c.status);
    }, { timeout: 60_000, intervals: [2_000] }).toEqual(['200']);
    expect((await pv(request)).sent).toBe((await pv(request)).current);
    expect((await pv(request)).nextIn).toBeNull();
  });
});
