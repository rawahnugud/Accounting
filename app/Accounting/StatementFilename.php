<?php
declare(strict_types=1);

namespace App\Accounting;

use Symfony\Component\HttpFoundation\HeaderUtils;

final class StatementFilename
{
    private const TITLES = [
        'customer' => ['Account Statement', 'كشف حساب'],
        'internal' => ['Internal Statement', 'كشف حساب داخلي'],
        'supplier' => ['Internal Supplier Statement', 'كشف حساب مورد داخلي'],
        'analysis' => ['Internal Statement with Analysis', 'كشف حساب داخلي مع التحليل'],
        'detail' => ['Internal Profitability Statement', 'كشف الربحية الداخلي'],
        'summary' => ['Internal Profitability Summary', 'ملخص الربحية الداخلي'],
    ];

    public function __construct(
        private string $name,
        private string $from,
        private string $to,
        private bool $arabic,
    ) {}

    public function disposition(string $kind, string $extension, bool $preview = false): string
    {
        // Remove filesystem separators, control characters and direction overrides.
        $clean = preg_replace('~[\p{C}\s/\\\\:*?"<>|]+~u', ' ', $this->name) ?? '';
        $name = trim(mb_strcut(trim($clean, ' .'), 0, 130, 'UTF-8'), ' .');
        $ascii = trim(preg_replace('/[^a-zA-Z0-9&.,() _-]+/', ' ', $name), ' .');
        [$en, $ar] = self::TITLES[$kind];
        $filename = ($name !== '' ? $name : ($this->arabic ? 'حساب' : 'Account'))
            .' - '.($this->arabic ? $ar : $en).' - '.$this->period($this->arabic).'.'.$extension;
        $fallback = ($ascii !== '' ? $ascii : 'Account').' - '.$en.' - '.$this->period(false).'.'.$extension;

        return HeaderUtils::makeDisposition($preview ? 'inline' : 'attachment', $filename, $fallback);
    }

    private function period(bool $arabic): string
    {
        $months = ['يناير','فبراير','مارس','أبريل','مايو','يونيو','يوليو','أغسطس','سبتمبر','أكتوبر','نوفمبر','ديسمبر'];
        $start = new \DateTimeImmutable($this->from);
        $end = new \DateTimeImmutable($this->to);
        $month = static fn ($date) => $arabic ? $months[(int)$date->format('n') - 1] : $date->format('M');
        $last = $end->format('d').' '.$month($end).' '.$end->format('Y');
        if ($this->from === $this->to) {
            return $last;
        }
        if ($start->format('Y-m') === $end->format('Y-m')) {
            return $start->format('d').'-'.$last;
        }
        $year = $start->format('Y') === $end->format('Y') ? '' : ' '.$start->format('Y');
        return $start->format('d').' '.$month($start).$year.' - '.$last;
    }
}
