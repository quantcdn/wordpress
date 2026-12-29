// @ts-check
const { test, expect } = require('@playwright/test');
const { resetPlugin, configurePlugin, mockState, wpEval, wp } = require('../lib/wp');
const { processQueue, queueStatus } = require('../lib/queue');

// The rule that Formidable Forms writes: a request without a referer of this site is refused.
const RULES = 'RewriteEngine on\nRewriteCond %{HTTP_REFERER} !^http(s)?://(www\\.)?example\\.test/.*$ [NC]\nRewriteRule \\.*$ - [F]\n';

const CREATE = `
require_once ABSPATH . "wp-admin/includes/image.php";
$u = wp_upload_dir()["basedir"];
foreach (["e2e-private", "e2e-open"] as $d) {
  wp_mkdir_p("$u/$d");
  $i = imagecreatetruecolor(900, 700); imagepng($i, "$u/$d/scan one.png");
  file_put_contents("$u/$d/statement.pdf", "%PDF-1.4 $d");
  foreach (["scan one.png" => "image/png", "statement.pdf" => "application/pdf"] as $f => $t) {
    $id = wp_insert_attachment(["post_title" => "e2e $d $f", "post_mime_type" => $t, "post_status" => "inherit"], "$u/$d/$f");
    if ($t === "image/png") wp_update_attachment_metadata($id, wp_generate_attachment_metadata($id, "$u/$d/$f"));
    echo $id, " ";
  }
}
file_put_contents("$u/e2e-private/.htaccess", base64_decode("${Buffer.from(RULES).toString('base64')}"));`;

const REMOVE = `
$u = wp_upload_dir()["basedir"];
foreach (["e2e-private", "e2e-open"] as $d) { array_map("unlink", array_merge(glob("$u/$d/*") ?: [], glob("$u/$d/.htaccess") ?: [])); @rmdir("$u/$d"); }`;

test.describe('private files in the uploads folder', () => {
  test.setTimeout(180_000);
  /** @type {string[]} */
  let ids = [];

  test.beforeEach(async () => {
    await resetPlugin();
    configurePlugin({ mode: 'static' });
    ids = wpEval(CREATE).trim().split(/\s+/);
  });

  test.afterEach(() => {
    wp(['post', 'delete', ...ids, '--force'], { allowFailure: true });
    wpEval(REMOVE);
  });

  test('a full push uploads open files and leaves protected files out', async ({ request }) => {
    expect((await request.get('/wp-content/uploads/e2e-private/statement.pdf')).status()).toBe(403);
    expect((await request.get('/wp-content/uploads/e2e-open/statement.pdf')).status()).toBe(200);

    wp(['quant', 'sync', '--all']);
    processQueue();
    await expect.poll(() => queueStatus().pending + queueStatus().processing, { timeout: 120_000 }).toBe(0);
    expect(queueStatus().failed).toBe(0);

    const files = Object.keys((await mockState()).files).map(decodeURIComponent);
    expect(files.filter((f) => f.includes('e2e-private'))).toEqual([]);
    expect(files).toContain('/wp-content/uploads/e2e-open/statement.pdf');
    expect(files).toContain('/wp-content/uploads/e2e-open/scan one.png');
    expect(files.some((f) => /e2e-open\/scan one-\d+x\d+\.png$/.test(f)), 'resized image').toBe(true);
  });
});
