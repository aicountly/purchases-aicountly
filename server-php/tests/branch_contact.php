<?php

declare(strict_types=1);

/**
 * The buyer's mobile and email on the purchase order, from Manage's branch master.
 *
 *   - which branch is asked about: the order's own, else the company's head office (PrintContact::branchId)
 *   - what an answer means: branch/info's `email` / `mobile` are final, empty included; no answer, or
 *     an older Manage without the keys, falls back to the company row (PrintContact::resolve)
 *   - where it prints: one line under the header's GSTIN line and in "Bill to"; nothing when there
 *     is no contact, and the document is then exactly what it was
 *   - PurchaseOrderService::document() against the stub's Manage (GET branch/info/{bo_id}), with
 *     Manage's branch route down and answering as an older Manage
 *
 *   server-php/tests/run.sh
 */

namespace Aicountly\Api;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../src/Env.php';
require __DIR__ . '/../src/Autoload.php';

Env::load(__DIR__ . '/../.env');

use Aicountly\Api\Domain\PurchaseOrderService;
use Aicountly\Api\Pdf\PdfText;
use Aicountly\Api\Pdf\PrintContact;
use Aicountly\Api\Pdf\PurchaseOrderDocument;

$passed = 0;
$failed = 0;

function check(string $name, callable $fn): void
{
    global $passed, $failed;
    Context::forgetVerified();
    Permissions::forget();
    try {
        $fn();
        echo "  ok    {$name}\n";
        $passed++;
    } catch (\Throwable $e) {
        echo "  FAIL  {$name}\n        {$e->getMessage()}\n";
        if (getenv('VERBOSE')) {
            echo '        ' . $e->getFile() . ':' . $e->getLine() . "\n";
        }
        $failed++;
    }
}

function same(mixed $expected, mixed $actual, string $what): void
{
    if ($expected !== $actual) {
        throw new \RuntimeException(sprintf('%s: expected %s, got %s', $what, var_export($expected, true), var_export($actual, true)));
    }
}

function ok(bool $condition, string $what): void
{
    if (!$condition) {
        throw new \RuntimeException($what);
    }
}

function owner(): Auth
{
    $r = new \ReflectionClass(Auth::class);
    $auth = $r->newInstanceWithoutConstructor();
    foreach (['uuid' => 'user-owner', 'kind' => 'user', 'sourceApp' => 'purchases', 'sesKey' => 'stub-ses-key.role-1', 'session' => ['name' => 'user-owner']] as $prop => $value) {
        $r->getProperty($prop)->setValue($auth, $value);
    }

    return $auth;
}

/** What Manage's companyinfo adds to the stub's company row: {"<cmp_id>": {comp_email, ho_id, …}}. */
function companySays(array $byCompany): void
{
    file_put_contents(sys_get_temp_dir() . '/stub-manage-company-extra.json', json_encode($byCompany));
}

/** What Manage's branch master answers for a branch: {"<bo_id>": {email, mobile, contact}}. */
function branchSays(array $byBranch): void
{
    file_put_contents(sys_get_temp_dir() . '/stub-manage-branch-info.json', json_encode($byBranch));
}

function stubMode(array $modes): void
{
    file_put_contents(sys_get_temp_dir() . '/stub-mode.json', json_encode($modes));
}

function resetAll(): void
{
    require_once __DIR__ . '/reset.php';
    resetPurchaseTables();
    foreach (['stub-manage-company-extra.json', 'stub-manage-branch-info.json', 'stub-mode.json', 'stub-requests.jsonl'] as $file) {
        @unlink(sys_get_temp_dir() . '/' . $file);
    }
    Permissions::forget();
}

/** An issued order under a branch (0 = company-level), and its document's text. */
function printedOrder(int $boId): string
{
    $auth = owner();
    // Enter the company as a request does (the owner is seated on first entry), then raise the
    // order under the branch.
    $_GET = ['cmp_id' => '88', 'fy_id' => '6', 'bo_id' => '0'];
    Context::forgetVerified();
    Permissions::forget();
    Context::fromRequest()->assertAllowed($auth);
    $ctx = Context::of(88, 6, $boId);
    $orders = new PurchaseOrderService($ctx, $auth);
    $po = $orders->create(['supplier_account_id' => 601, 'supplier_name' => 'Deccan Steel Traders', 'po_date' => '2026-09-01',
        'lines' => [['item_id' => 201, 'unit_id' => 1, 'ordered_qty' => 10, 'agreed_rate' => 250, 'estimated_tax_pc' => 18, 'warehouse_id' => 3]]]);
    $orders->submit((int) $po['po_id']);
    $orders->issue((int) $po['po_id']);
    @unlink(sys_get_temp_dir() . '/stub-requests.jsonl');

    return PdfText::extract($orders->document((int) $po['po_id'])['pdf']);
}

/** The branch/info calls the stub's Manage received since the last printedOrder(). */
function branchInfoCalls(): array
{
    $calls = [];
    foreach (array_map(static fn ($l) => json_decode($l, true), @file(sys_get_temp_dir() . '/stub-requests.jsonl') ?: []) as $r) {
        if (is_array($r) && str_contains((string) ($r['path'] ?? ''), '/branch/info/')) {
            $calls[] = $r;
        }
    }

    return $calls;
}

/** An order as PurchaseOrderService stores it, enough of it for render(). */
function order(): array
{
    $rows = [['line_no' => 1, 'item_id' => 201, 'description' => null, 'hsn_sac' => null, 'ordered_qty' => 10, 'agreed_rate' => 250,
        'discount_amount' => 0, 'estimated_tax_pc' => 18, 'line_amount' => 2500.0, 'estimated_tax' => 450.0]];
    $t = PurchaseOrderService::totals($rows, 0, 0);

    return ['po_no' => 'PO-0001', 'po_date' => '2026-10-20', 'cmp_id' => 88, 'supplier_account_id' => 601, 'supplier_name_snapshot' => 'Deccan Steel Traders',
        'currency_code' => 'INR', 'subtotal_amount' => $t['subtotal'], 'discount_amount' => $t['discount'], 'freight_amount' => $t['freight'],
        'other_charges' => $t['other'], 'estimated_tax_amount' => $t['tax'], 'total_amount' => $t['total'], 'lines' => $rows,
        'promised_date' => '2026-10-30', 'payment_terms' => '30 days'];
}

const COMPANY = ['comp_name' => 'Stub Trading Co', 'ro_adrs1' => '12 MG Road', 'ro_city' => 'Bengaluru', 'ro_pin' => '560001', 'ro_state' => '9'];
const PARTIES = ['buyer' => ['gstin' => '29AAACS1234A1ZY', 'state_code' => '29']];

echo "\nBranch contact on prints (the buyer's mobile and email from Manage's branch master)\n";

// --- which branch -------------------------------------------------------------------------------------

check('branch: the order\'s own branch; a company-level order asks about the head office, when companyinfo names one', function () {
    $company = ['ho_id' => 30, 'branch_list' => [['id' => 30, 'name' => 'Head Office', 'is_head_office' => true], ['id' => 31, 'name' => 'Warehouse South', 'is_head_office' => false]]];
    same(31, PrintContact::branchId(['bo_id' => 31], $company), 'the order\'s branch, not the head office');
    same(31, PrintContact::branchId(['bo_id' => '31'], $company), 'as the database returns it');
    same(31, PrintContact::branchId(['bo_id' => 31], []), 'the order\'s branch when companyinfo did not answer');
    same(30, PrintContact::branchId(['bo_id' => 0], $company), 'a company-level order: ho_id');
    same(30, PrintContact::branchId(['bo_id' => null], $company), 'bo_id null');
    same(30, PrintContact::branchId([], $company), 'no bo_id at all');
    same(31, PrintContact::branchId([], ['branch_list' => [['id' => 30, 'name' => 'A', 'is_head_office' => false], ['id' => 31, 'name' => 'B', 'is_head_office' => true]]]), 'no ho_id: the branch flagged as head office');
    same(7, PrintContact::branchId([], ['ho_id' => null, 'branch_list' => [['bo_id' => 7, 'mark_ho' => 1]]]), 'the branch master\'s own keys');
    same(0, PrintContact::branchId([], ['branch_list' => [['id' => 30, 'name' => 'Main Branch'], ['id' => 31, 'name' => 'Warehouse South']]]), 'no head office named: none — not the first branch');
    same(0, PrintContact::branchId(['bo_id' => 0], []), 'nothing known: none');
    same(0, PrintContact::branchId(['bo_id' => -4], ['ho_id' => 'x', 'branch_list' => 'nope']), 'junk is no branch');
});

// --- what the answers mean ----------------------------------------------------------------------------

check('contact: branch/info\'s email and mobile are final, empty included; no answer or no keys is the company row', function () {
    $company = ['comp_email' => 'accounts@stub.example', 'comp_mobile' => '9000000001', 'comp_tel' => '080-1111', 'wa_no' => '9000000002'];
    same(['mobile' => '9876543210', 'email' => 'south@stub.example'], PrintContact::resolve(['email' => 'south@stub.example', 'mobile' => '9876543210'], $company), 'the branch\'s values');
    same(['mobile' => '', 'email' => ''], PrintContact::resolve(['email' => '', 'mobile' => ''], $company), 'answered empty: nothing, not the company\'s');
    same(['mobile' => '', 'email' => 'south@stub.example'], PrintContact::resolve(['email' => 'south@stub.example', 'mobile' => null], $company), 'one of the two');
    same(['mobile' => '9876543210', 'email' => 'south@stub.example'],
        PrintContact::resolve(['email' => ' south@stub.example ', 'mobile' => "9876543210\n", 'contact' => ['same_as_company' => false, 'email' => 'held@stub.example', 'mobile' => '1']], $company),
        'trimmed; `contact` (what the branch master holds) is never printed');
    $companys = ['mobile' => '9000000001', 'email' => 'accounts@stub.example'];
    same($companys, PrintContact::resolve(null, $company), 'no branch, or the call failed: the company row');
    same($companys, PrintContact::resolve(['bo_id' => 31, 'hobo_name' => 'Warehouse South', 'contact' => ['email' => 'held@stub.example']], $company), 'an older Manage, without the keys: the company row');
    same('080-1111', PrintContact::resolve(null, ['comp_mobile' => ' ', 'comp_tel' => '080-1111', 'wa_no' => '9000000002'])['mobile'], 'no mobile: the telephone');
    same('9000000002', PrintContact::resolve(null, ['wa_no' => '9000000002'])['mobile'], 'then the WhatsApp number');
    same(['mobile' => '', 'email' => ''], PrintContact::resolve(null, []), 'nothing anywhere');
    same(['mobile' => '', 'email' => ''], PrintContact::resolve(null, ['comp_email' => ['x'], 'comp_mobile' => null]), 'not text: nothing');
});

// --- where it prints ----------------------------------------------------------------------------------

check('print: one line under the GSTIN line and in "Bill to", each part only when there is one', function () {
    $po = order();
    $text = PdfText::extract(PurchaseOrderDocument::render($po, COMPANY + ['print_mobile' => '9876543210', 'print_email' => 'south@stub.example'], [], str_repeat('a', 64), PARTIES));
    ok(str_contains($text, 'Mobile 9876543210  ·  Email south@stub.example'), 'the header line');
    same(2, substr_count($text, 'Mobile 9876543210'), 'the mobile: header and Bill to');
    same(2, substr_count($text, 'Email south@stub.example'), 'the email: header and Bill to');
    ok(strpos($text, 'GSTIN 29AAACS1234A1ZY') < strpos($text, 'Mobile 9876543210'), 'under the GSTIN line');
    ok(str_contains($text, 'GSTIN 29AAACS1234A1ZY  ·  State Karnataka (29)') && str_contains($text, '12 MG Road, Bengaluru, 560001'), 'GSTIN, state and address as before');

    $mobileOnly = PdfText::extract(PurchaseOrderDocument::render($po, COMPANY + ['print_mobile' => '9876543210', 'print_email' => ''], [], str_repeat('a', 64), PARTIES));
    ok(str_contains($mobileOnly, 'Mobile 9876543210') && !str_contains($mobileOnly, 'Email') && !str_contains($mobileOnly, 'Mobile 9876543210  ·'), 'a mobile alone');
    $emailOnly = PdfText::extract(PurchaseOrderDocument::render($po, COMPANY + ['print_email' => 'south@stub.example'], [], str_repeat('a', 64), PARTIES));
    ok(str_contains($emailOnly, 'Email south@stub.example') && !str_contains($emailOnly, 'Mobile'), 'an email alone');
});

check('print: no contact — not supplied, or empty — is the document exactly as it was; the company row is never printed by render()', function () {
    $po = order();
    $before = PurchaseOrderDocument::render($po, COMPANY, [], str_repeat('a', 64), PARTIES);
    $empty = PurchaseOrderDocument::render($po, COMPANY + ['print_mobile' => '', 'print_email' => ''], [], str_repeat('a', 64), PARTIES);
    ok($before === $empty, 'empty values: the same bytes as a call that supplies none');
    $text = PdfText::extract($before);
    ok(!str_contains($text, 'Mobile') && !str_contains($text, 'Email'), 'no contact line');
    $row = PurchaseOrderDocument::render($po, COMPANY + ['comp_email' => 'accounts@stub.example', 'comp_mobile' => '9000000001'], [], str_repeat('a', 64), PARTIES);
    ok($before === $row, 'comp_email / comp_mobile alone print nothing: the caller decides (PrintContact::resolve)');
    $with = PurchaseOrderDocument::render($po, COMPANY + ['print_mobile' => '9876543210'], [], str_repeat('a', 64), PARTIES);
    ok($before !== $with, 'and a contact does change it');
});

// --- the order's document, against the stub's Manage --------------------------------------------------

check('document: an order under a branch prints that branch\'s mobile and email, asked of Manage with the session', function () {
    resetAll();
    companySays(['88' => ['comp_email' => 'accounts@stub.example', 'comp_mobile' => '9000000001', 'ho_id' => 30]]);
    branchSays(['31' => ['email' => 'south@stub.example', 'mobile' => '9876543210', 'contact' => ['same_as_company' => false, 'email' => 'south@stub.example', 'mobile' => '9876543210']]]);
    $text = printedOrder(31);
    ok(str_contains($text, 'Mobile 9876543210  ·  Email south@stub.example'), 'the branch\'s own values');
    ok(!str_contains($text, 'accounts@stub.example') && !str_contains($text, '9000000001'), 'not the company\'s');
    $calls = branchInfoCalls();
    same(1, count($calls), 'Manage was asked once');
    ok(str_ends_with((string) $calls[0]['path'], '/branch/info/31'), 'about the order\'s branch, not the head office: ' . $calls[0]['path']);
    same('88', (string) ($calls[0]['query']['cmp_id'] ?? ''), 'of this company');
    same('Bearer stub-ses-key.role-1', $calls[0]['headers']['authorization'] ?? null, 'with the user\'s session');
});

check('document: what Manage resolved is printed as it is — the company\'s through the branch, and an empty answer as no line', function () {
    resetAll();
    companySays(['88' => ['comp_email' => 'accounts@stub.example', 'comp_mobile' => '9000000001']]);
    // "Same as company": Manage answers the company's values at the top level, the branch master holds none.
    branchSays(['31' => ['email' => 'accounts@stub.example', 'mobile' => '9000000001', 'contact' => ['same_as_company' => true, 'email' => '', 'mobile' => '']]]);
    ok(str_contains(printedOrder(31), 'Mobile 9000000001  ·  Email accounts@stub.example'), 'same as company');

    // Answered with the keys, both empty — and what the branch master holds is not a fallback either.
    branchSays(['31' => ['email' => '', 'mobile' => '', 'contact' => ['same_as_company' => false, 'email' => 'held@stub.example', 'mobile' => '9111111111']]]);
    $text = printedOrder(31);
    ok(!str_contains($text, 'Mobile') && !str_contains($text, 'Email'), 'answered empty: no contact line, not the company row');
    ok(str_contains($text, 'PURCHASE ORDER') && str_contains($text, 'Bill to'), 'and the document is printed');
});

check('document: Manage\'s branch route down, or an older Manage without the keys, prints the company row', function () {
    resetAll();
    companySays(['88' => ['comp_email' => 'accounts@stub.example', 'comp_mobile' => '', 'comp_tel' => '080-1111', 'wa_no' => '9000000002']]);
    branchSays(['31' => ['email' => 'south@stub.example', 'mobile' => '9876543210']]);

    stubMode(['manage_branch_info_down' => true]);
    $down = printedOrder(31);
    same(1, count(branchInfoCalls()), 'Manage was asked');
    ok(str_contains($down, 'Mobile 080-1111  ·  Email accounts@stub.example'), 'down: comp_email, and comp_tel where there is no comp_mobile');
    ok(!str_contains($down, 'south@stub.example'), 'nothing of the branch');

    stubMode(['manage_branch_info_legacy' => true]);
    $legacy = printedOrder(31);
    same(1, count(branchInfoCalls()), 'Manage was asked');
    ok(str_contains($legacy, 'Mobile 080-1111  ·  Email accounts@stub.example'), 'no email / mobile keys: the company row');

    // And a company with no contact of its own: the document, with no contact line.
    companySays(['88' => []]);
    $bare = printedOrder(31);
    ok(!str_contains($bare, 'Mobile') && !str_contains($bare, 'Email') && str_contains($bare, 'PURCHASE ORDER'), 'nothing to fall back to: no line');
});

check('document: a company-level order asks about the head office; with none named, Manage is not asked and the company row prints', function () {
    resetAll();
    companySays(['88' => ['comp_email' => 'accounts@stub.example', 'comp_mobile' => '9000000001', 'ho_id' => 30]]);
    branchSays(['30' => ['email' => 'ho@stub.example', 'mobile' => '9222222222']]);
    $text = printedOrder(0);
    $calls = branchInfoCalls();
    same(1, count($calls), 'Manage was asked once');
    ok(str_ends_with((string) $calls[0]['path'], '/branch/info/30'), 'about the head office: ' . $calls[0]['path']);
    ok(str_contains($text, 'Mobile 9222222222  ·  Email ho@stub.example'), 'the head office\'s values');

    // The stub's own companyinfo names no head office (branch_list without the flag, no ho_id).
    companySays(['88' => ['comp_email' => 'accounts@stub.example', 'comp_mobile' => '9000000001']]);
    $text = printedOrder(0);
    same(0, count(branchInfoCalls()), 'no branch to ask about');
    ok(str_contains($text, 'Mobile 9000000001  ·  Email accounts@stub.example'), 'the company row');

    // No contact anywhere: as the document always was.
    resetAll();
    $text = printedOrder(0);
    ok(!str_contains($text, 'Mobile') && !str_contains($text, 'Email'), 'no contact line');
    ok(str_contains($text, 'GSTIN ') && str_contains($text, 'Bill to') && str_contains($text, 'Authorised signatory'), 'the rest of the document');
});

resetAll();

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
