<?php
declare(strict_types=1);

namespace App;

use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/** Small line icons that explain buttons, task links and folds at a glance. */
final class Icons extends AbstractExtension
{
    private const PATHS = [
        // Tasks, keyed by task code.
        'sale' => 'M2 9a3 3 0 0 0 0 6v2a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-2a3 3 0 0 0 0-6V7a2 2 0 0 0-2-2H4a2 2 0 0 0-2 2ZM13 5v2M13 17v2M13 11v2',
        'reissue' => 'M21 12a9 9 0 1 1-3-6.7L21 8M21 3v5h-5',
        'refund' => 'M9 14 4 9l5-5M4 9h10.5a5.5 5.5 0 0 1 0 11H11',
        'receipt' => 'M12 3v12M7 10l5 5 5-5M5 21h14',
        'supplier_payment' => 'M12 21V9M7 14l5-5 5 5M5 3h14',
        'transfer' => 'M17 1l4 4-4 4M3 11V9a4 4 0 0 1 4-4h14M7 23l-4-4 4-4M21 13v2a4 4 0 0 1-4 4H3',
        'balance_transfer' => 'M8 3 4 7l4 4M4 7h16M16 21l4-4-4-4M20 17H4',
        'fee' => 'M4 2v20l3-2 3 2 2-2 2 2 3-2 3 2V2l-3 2-3-2-2 2-2-2-3 2ZM8 8h8M8 12h8M8 16h5',
        'customer_refund' => 'M9 14 4 9l5-5M4 9h10.5a5.5 5.5 0 0 1 0 11H11',
        'supplier_refund' => 'M15 14l5-5-5-5M20 9H9.5a5.5 5.5 0 0 0 0 11H13',
        'payroll' => 'M20 7H5a2 2 0 0 1 0-4h13v4M3 5v14a2 2 0 0 0 2 2h15V7M16 14h.01',
        'salary_payment' => 'M2 6h20v12H2zM12 15a3 3 0 1 0 0-6 3 3 0 0 0 0 6M6 12h.01M18 12h.01',
        'advance' => 'M8 14a6 6 0 1 0 0-12 6 6 0 0 0 0 12M18.1 10.4A6 6 0 1 1 10.3 18M7 6h1v4',
        'recovery' => 'M12 22a10 10 0 1 0 0-20 10 10 0 0 0 0 20M8 12h8',
        'liability' => 'M9 2h6v4H9zM16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2M9 12h6M9 16h6',
        'loan' => 'M3 21h18M5 21V10M19 21V10M9 21v-7M15 21v-7M2 10l10-7 10 7Z',
        'repayment' => 'M22 11.1V12a10 10 0 1 1-5.9-9.1M22 4 12 14l-3-3',
        'opening' => 'M4 22V4s1-1 4-1 5 2 8 2 4-1 4-1v11s-1 1-4 1-5-2-8-2-4 1-4 1',
        'opening_party' => 'M4 22V4s1-1 4-1 5 2 8 2 4-1 4-1v11s-1 1-4 1-5-2-8-2-4 1-4 1',
        'deposit' => 'M12 22a10 10 0 1 0 0-20 10 10 0 0 0 0 20M12 8v8M8 12h8',
        'withdrawal' => 'M12 22a10 10 0 1 0 0-20 10 10 0 0 0 0 20M8 12h8',
        'reverse' => 'M3 12a9 9 0 1 0 3-6.7L3 8M3 3v5h5',
        // Task groups and dashboard folds.
        'Sales and tickets' => 'M2 9a3 3 0 0 0 0 6v2a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-2a3 3 0 0 0 0-6V7a2 2 0 0 0-2-2H4a2 2 0 0 0-2 2ZM13 5v2M13 17v2M13 11v2',
        'Money in and out' => 'M20 7H5a2 2 0 0 1 0-4h13v4M3 5v14a2 2 0 0 0 2 2h15V7M16 14h.01',
        'Staff and creditors' => 'M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8M23 21v-2a4 4 0 0 0-3-3.9M16 3.1a4 4 0 0 1 0 7.8',
        'Balances and corrections' => 'M12 3v18M7 21h10M3 7h18M6 7l-3 7a3 3 0 0 0 6 0ZM18 7l-3 7a3 3 0 0 0 6 0Z',
        // Control panel shortcuts.
        'party' => 'M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8M19 8v6M22 11h-6',
        'user' => 'M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8M23 21v-2a4 4 0 0 0-3-3.9M16 3.1a4 4 0 0 1 0 7.8',
        'rate' => 'M17 1l4 4-4 4M3 11V9a4 4 0 0 1 4-4h14M7 23l-4-4 4-4M21 13v2a4 4 0 0 1-4 4H3',
        'rerate' => 'M17 1l4 4-4 4M3 11V9a4 4 0 0 1 4-4h14M7 23l-4-4 4-4M21 13v2a4 4 0 0 1-4 4H3',
        'cash' => 'M3 21h18M5 21V10M19 21V10M9 21v-7M15 21v-7M2 10l10-7 10 7Z',
        'supplier' => 'M1 3h15v13H1zM16 8h4l3 3v5h-7M5.5 21a2.5 2.5 0 1 0 0-5 2.5 2.5 0 0 0 0 5M18.5 21a2.5 2.5 0 1 0 0-5 2.5 2.5 0 0 0 0 5',
        'import' => 'M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4M17 8l-5-5-5 5M12 3v15',
        'home' => 'M3 10l9-7 9 7v10H3zM9 20v-6h6v6',
        'more' => 'M5 12h.01M12 12h.01M19 12h.01',
        // Actions.
        'save' => 'M20 6 9 17l-5-5',
        'check' => 'M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12ZM12 15a3 3 0 1 0 0-6 3 3 0 0 0 0 6',
        'print' => 'M6 9V2h12v7M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2M6 14h12v8H6z',
        'download' => 'M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4M7 10l5 5 5-5M12 15V3',
        'filter' => 'M22 3H2l8 9.5V19l4 2v-8.5Z',
        'search' => 'M11 19a8 8 0 1 0 0-16 8 8 0 0 0 0 16M21 21l-4.3-4.3',
        'statement' => 'M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8ZM14 2v6h6M16 13H8M16 17H8',
        'chart' => 'M3 3v18h18M8 17v-4M13 17V8M18 17v-7',
        'calendar' => 'M5 4h14a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2ZM16 2v4M8 2v4M3 10h18',
        'edit' => 'M12 20h9M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4Z',
        'delete' => 'M3 6h18M8 6V4h8v2M19 6l-1 14H6L5 6M10 11v6M14 11v6',
        'close' => 'M18 6 6 18M6 6l12 12',
        'plus' => 'M12 5v14M5 12h14',
        'settings' => 'M4 21v-7M4 10V3M12 21v-9M12 8V3M20 21v-5M20 12V3M1 14h6M9 8h6M17 16h6',
        'list' => 'M8 6h13M8 12h13M8 18h13M3 6h.01M3 12h.01M3 18h.01',
        'signin' => 'M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4M10 17l5-5-5-5M15 12H3',
        'mail' => 'M4 4h16a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2ZM22 6l-10 7L2 6',
        'lock' => 'M5 11h14v11H5zM7 11V7a5 5 0 0 1 10 0v4',
        'info' => 'M12 22a10 10 0 1 0 0-20 10 10 0 0 0 0 20M12 16v-4M12 8h.01',
    ];

    public function getFunctions(): array
    {
        return [new TwigFunction('icon', [$this, 'icon'], ['is_safe' => ['html']])];
    }

    /** Unknown names render nothing, so a missing icon never breaks a page. */
    public function icon(string $name, string $class = 'icon'): string
    {
        $path = self::PATHS[$name] ?? null;
        return $path === null ? '' : '<svg class="'.$class.'" viewBox="0 0 24 24" aria-hidden="true"><path d="'.$path.'"/></svg>';
    }
}
