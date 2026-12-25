<?php
declare(strict_types=1);

namespace App;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

final class Language extends AbstractExtension implements EventSubscriberInterface
{
    private const COOKIE = 'mt_accounting_language';
    private ?array $arabic = null;

    public function __construct(private RequestStack $requests) {}

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::REQUEST => ['choose', 12], KernelEvents::RESPONSE => 'remember'];
    }

    public function choose(RequestEvent $event): void
    {
        $request = $event->getRequest();
        $choice = $request->query->all()['lang'] ?? null;
        $locale = in_array($choice, ['en','ar'], true) ? $choice : $request->cookies->get(self::COOKIE);
        $request->setLocale($locale === 'ar' ? 'ar' : 'en');
    }

    public function remember(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !in_array($request->query->all()['lang'] ?? null, ['en','ar'], true)) {
            return;
        }
        $event->getResponse()->headers->setCookie(Cookie::create(self::COOKIE, $request->getLocale(), strtotime('+1 year'),
            '/', null, $request->isSecure(), true, false, Cookie::SAMESITE_LAX));
    }

    public function getFilters(): array
    {
        return [new TwigFilter('ui', [$this,'label'])];
    }

    public function label(mixed $value): string
    {
        $text = (string)$value;
        if ($this->requests->getCurrentRequest()?->getLocale() !== 'ar' || $text === '') {
            return $text;
        }
        $this->arabic ??= json_decode(file_get_contents(dirname(__DIR__).'/resources/i18n/ar.json'), true, 512, JSON_THROW_ON_ERROR);
        $key = trim($text);
        $arabic = $this->arabic[$key] ?? $this->arabic[ucfirst($key)] ?? null;
        if ($arabic !== null) {
            return str_replace($key,$arabic,$text);
        }
        if (preg_match('/^Verify the historical exchange rate for ([A-Z]{3}) on (\d{4}-\d{2}-\d{2}) before importing\.$/', $text, $m)) {
            return 'تحقق من سعر الصرف التاريخي لعملة '.$m[1].' بتاريخ '.$m[2].' قبل الاستيراد.';
        }
        if (preg_match('/^No exchange rate for ([A-Z]{3}) yet\./', $text, $m)) {
            return 'لا يوجد سعر صرف لعملة '.$m[1].' بعد. يمكن للمسؤول إضافته من لوحة الإدارة عبر تحديد سعر الصرف.';
        }
        if (preg_match('/^Ticket (.+) is already on sale (D-\d+)\.$/u', $text, $m)) {
            return 'التذكرة '.$m[1].' مسجلة بالفعل في البيع '.$m[2].'.';
        }
        if (preg_match('/^Re-rated (\d+) entries\.$/', $text, $m)) {
            return 'تمت إعادة تسعير '.$m[1].' قيد.';
        }
        if (preg_match('/^Transfer #(\d+) recorded\.$/', $text, $m)) {
            return 'تم تسجيل التحويل رقم '.$m[1].'.';
        }
        if (preg_match('/^Use at most (\d) decimal places\.$/', $text, $m)) {
            return 'استخدم '.$m[1].' منازل عشرية كحد أقصى.';
        }
        if (preg_match('/^Check supplier statement row (\d+)\. No changes were made\.$/', $text, $m)) {
            return 'راجع السطر '.$m[1].' في كشف المورّد. لم يتغيّر شيء.';
        }
        if (preg_match('/^Statement missing document (D-\d+)\. No changes were made\.$/', $text, $m)) {
            return 'المستند '.$m[1].' غير موجود في الكشف. لم يتغيّر شيء.';
        }
        // Import check messages name a file, an account or an amount.
        foreach ([
            '/^New account · (.+)$/u' => 'حساب جديد · $1',
            '/^Already exists · (.+)$/u' => 'موجود مسبقاً · $1',
            '/^The lines add up to (.+) but the statement closes at (.+)\.$/u' => 'مجموع الأسطر $1 لكن الكشف يُغلق عند $2.',
            '/^The file shows a balance of (.+) but the lines add up to (.+)\.$/u' => 'يُظهر الملف رصيدًا قدره $1 لكن مجموع الأسطر $2.',
            '/^Type must be one of: (.+)\.$/u' => 'يجب أن يكون النوع أحد القيم: $1.',
            '/^(.+) already exists in ([A-Z]{3})\.$/u' => '$1 موجود بالفعل بعملة $2.',
            '/^(.+) is not an accounts or transactions template or an account statement from the old system\.$/u' => 'الملف $1 ليس قالب حسابات أو قالب عمليات ولا كشف حساب من النظام القديم.',
            '/^(.+) has no dated lines\.$/u' => 'الملف $1 لا يحتوي على أسطر مؤرخة.',
            '/^(.+) has no statement date\.$/u' => 'الملف $1 لا يحتوي على تاريخ الكشف.',
        ] as $pattern => $arabic) {
            if (preg_match($pattern, $text)) {
                return preg_replace($pattern, $arabic, $text);
            }
        }
        if (preg_match('/^Check (\w+)\.$/', $text, $m)) {
            return 'تحقق من الحقل: '.($this->arabic[ucfirst($m[1])] ?? $m[1]).'.';
        }
        return $text;
    }
}
