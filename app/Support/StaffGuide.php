<?php

namespace App\Support;

use App\Models\WebAccount;
use App\Services\Finance\PaymentScheduleService;

/** «دليل الموقع»: where each screen of the desktop program is now. Only the screens the account may open are listed. */
final class StaffGuide
{
    /** Name in the desktop's menus => [menu item of the site, other words people type for it]. */
    private const SCREENS = [
        'New Application' => ['new_application', 'zero full طلب استمارة أولية مشروع'],
        'Search' => ['requests', 'projects بحث مشاريع طلبات'],
        'Task Board' => ['follow', 'tasks مهام'],
        'Statistics' => ['reports', 'chart إحصاء رسم'],
        'Check List' => ['checklist', 'committee لجنة'],
        'Loans & Payments' => ['loans', 'instalments installments قرض أقساط مالية'],
        'Payments Schedule' => ['payments', 'instalments installments دفعات أقساط'],
        'Purchasing' => ['purchases', 'شراء'],
        'Executive Files' => ['executive_files', 'legal قانوني حجز'],
        'Attachments' => ['attachments', 'pictures صور ملفات'],
        'Visit Forms' => ['kobo', 'kobo زيارة استمارة'],
        'Visit Dates Schedule' => ['visit_schedule', 'مواعيد زيارة'],
        'Visit Results' => ['visit_results', 'نتائج زيارة'],
        'Visitors Statistics' => ['visitor_statistics', 'زوار'],
        'New Special Case' => ['special_cases', 'مراجعة'],
        'New Profession Meeting' => ['meetings', 'اجتماع مهنة'],
        'Profession Meeting Statistics' => ['meetings_report', 'اجتماع'],
        'Check ID Number' => ['national_number', 'هوية رقم وطني'],
        'Notification' => ['notifications', 'message رسالة إشعار'],
        'Street, Donors, Aid' => ['lookups', 'lists شارع مانح كاهن تعديل'],
        'Users' => ['accounts', 'roles مستخدم صلاحيات'],
        'Log' => ['audit', 'سجل'],
    ];

    /** @return list<array{old: string, label: string, url: string, icon: string, words: string}> */
    public static function screens(WebAccount $account): array
    {
        $open = [];
        foreach (Navigation::for($account) as $items) {
            foreach ($items as $item) {
                $open[$item['key']] = ['url' => $item['url'], 'icon' => $item['icon'], 'label' => __('hc.nav_'.$item['key'])];
            }
        }
        foreach (VisitsHub::tabs($account) as $tab) {
            $key = ['results' => 'visit_results', 'statistics' => 'visitor_statistics'][$tab['key']] ?? null;
            if ($key !== null) {
                $open[$key] = ['url' => $tab['url'], 'icon' => $tab['icon'], 'label' => $tab['label']];
            }
        }
        // The instalment schedule is a tab of the loans page, for who may see what was paid (MoneyAccess).
        if (isset($open['loans']) && app(PaymentScheduleService::class)->cities($account)->isNotEmpty()) {
            $open['payments'] = ['url' => route('finance.payments', ['locale' => app()->getLocale()]), 'icon' => 'calendar', 'label' => __('hc.nav_payments')];
        }
        $out = [];
        foreach (self::SCREENS as $old => [$key, $words]) {
            if (isset($open[$key])) {
                $out[] = ['old' => $old, 'words' => $words, ...$open[$key]];
            }
        }

        return $out;
    }
}
