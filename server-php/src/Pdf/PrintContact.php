<?php

declare(strict_types=1);

namespace Aicountly\Api\Pdf;

/**
 * The buyer's mobile and email as a printed document carries them.
 *
 * Manage's branch master owns them. GET branch/info/{bo_id} answers `email` and `mobile` already
 * resolved for printing: the branch's own, or — field by field — the company's when the branch
 * has none or is set to "Same as company". Its `contact` block is what the branch master itself
 * holds, for edit forms; nothing is printed from it.
 *
 * Read at the moment of printing and never stored here (ApiClient: data another product owns is
 * read live). Pure: PurchaseOrderService::document() does the asking, this decides what the
 * answers mean.
 */
final class PrintContact
{
    /**
     * The branch whose contact the order prints: the order's own branch; for a company-level
     * order (no bo_id) the company's head office, when Manage's companyinfo names one — `ho_id`,
     * else the branch_list row flagged as head office. 0 when there is none to ask about.
     *
     * @param array<string, mixed> $po      the order
     * @param array<string, mixed> $company Manage's companyinfo, or []
     */
    public static function branchId(array $po, array $company): int
    {
        $own = self::id($po['bo_id'] ?? null);
        if ($own > 0) {
            return $own;
        }
        $headOffice = self::id($company['ho_id'] ?? null);
        if ($headOffice > 0) {
            return $headOffice;
        }
        foreach (is_array($company['branch_list'] ?? null) ? $company['branch_list'] : [] as $branch) {
            if (!is_array($branch)) {
                continue;
            }
            $flag = $branch['is_head_office'] ?? $branch['mark_ho'] ?? $branch['is_ho'] ?? null;
            if ($flag === true || $flag === 1 || $flag === '1') {
                $id = self::id($branch['id'] ?? $branch['bo_id'] ?? $branch['branch_id'] ?? null);
                if ($id > 0) {
                    return $id;
                }
            }
        }

        return 0;
    }

    /**
     * What to print.
     *
     * A branch/info answer that carries the `email` / `mobile` keys is final, empty included:
     * Manage has already fallen back to the company where the branch has nothing, so an empty
     * value means there is nothing to print — not "ask the company row".
     *
     * No answer — no branch, the call failed, or an older Manage that sends neither key — falls
     * back to the company row: comp_email, and comp_mobile, then comp_tel, then wa_no.
     *
     * @param array<string, mixed>|null $branchInfo the `data` of branch/info, or null when there is none
     * @param array<string, mixed>      $company    Manage's companyinfo, or []
     * @return array{mobile: string, email: string}
     */
    public static function resolve(?array $branchInfo, array $company): array
    {
        if ($branchInfo !== null && (array_key_exists('email', $branchInfo) || array_key_exists('mobile', $branchInfo))) {
            return ['mobile' => self::value($branchInfo['mobile'] ?? null), 'email' => self::value($branchInfo['email'] ?? null)];
        }
        $mobile = '';
        foreach (['comp_mobile', 'comp_tel', 'wa_no'] as $key) {
            $mobile = self::value($company[$key] ?? null);
            if ($mobile !== '') {
                break;
            }
        }

        return ['mobile' => $mobile, 'email' => self::value($company['comp_email'] ?? null)];
    }

    /**
     * The printed parts, each only when there is something to print: ["Mobile 98…", "Email office@…"].
     *
     * @param array<string, mixed> $company the company row as render() receives it (print_mobile, print_email)
     * @return list<string>
     */
    public static function parts(array $company): array
    {
        $parts = [];
        $mobile = self::value($company['print_mobile'] ?? null);
        if ($mobile !== '') {
            $parts[] = 'Mobile ' . $mobile;
        }
        $email = self::value($company['print_email'] ?? null);
        if ($email !== '') {
            $parts[] = 'Email ' . $email;
        }

        return $parts;
    }

    private static function id(mixed $value): int
    {
        return is_int($value) || (is_string($value) && preg_match('/^\d{1,18}$/', $value) === 1) ? (int) $value : 0;
    }

    /** One line of text: a scalar, trimmed, with line breaks and runs of space folded. */
    private static function value(mixed $value): string
    {
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            return '';
        }

        return trim((string) preg_replace('/\s+/u', ' ', (string) $value));
    }
}
