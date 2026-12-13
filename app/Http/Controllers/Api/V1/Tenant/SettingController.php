<?php

namespace App\Http\Controllers\Api\V1\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Tenant\ActivityLog;
use App\Models\Tenant\Setting;
use App\Services\Payments\SchoolFedaPay;
use App\Support\NotificationEvents;
use App\Support\SettingDefaults;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class SettingController extends Controller
{
    protected const RULES = [
        'identity' => ['name' => 'required|string|max:150', 'primary_color' => 'nullable|regex:/^#[0-9A-Fa-f]{6}$/', 'motto' => 'nullable|string|max:150'],
        'contact' => ['address' => 'nullable|string|max:255', 'phone' => 'nullable|string|max:30', 'email' => 'nullable|email', 'legal_id' => 'nullable|string|max:60', 'tax_id' => 'nullable|string|max:60'],
        'year' => ['academic_year_id' => 'nullable|integer', 'period_type' => 'nullable|in:trimester,semester', 'week_days' => 'nullable|array'],
        'grading' => ['max_score' => 'required|numeric|min:1|max:100', 'pass_mark' => 'required|numeric|min:0', 'rounding' => 'required|in:0.01,0.1,0.25,0.5', 'lock_after_validation' => 'nullable|in:yes,no', 'composition_weight' => 'nullable|numeric|min:0|max:100'],
        'reports' => [
            'show_rank' => 'nullable|in:yes,no', 'show_class_average' => 'nullable|in:yes,no', 'decisions' => 'nullable|string|max:2000',
            'header_lines' => 'nullable|string|max:600', 'header_logo' => 'nullable|in:left,center,none',
            'header_show' => 'nullable|array', 'header_show.*' => 'in:motto,address,phone,email,legal_id',
            'header_title' => 'nullable|string|max:80', 'show_student_photo' => 'nullable|in:yes,no',
            'signature_title' => 'nullable|string|max:80', 'signatory_name' => 'nullable|string|max:80',
            'design_preset' => 'nullable|in:classic,modern,official,custom', 'accent_color' => ['nullable', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'font_family' => 'nullable|in:sans,serif', 'page_border' => 'nullable|in:none,thin,double',
            'header_align' => 'nullable|in:center,left', 'logo_size' => 'nullable|in:small,medium,large',
            'header_divider' => 'nullable|in:yes,no', 'title_style' => 'nullable|in:band,line,plain',
            'student_layout' => 'nullable|in:plain,card', 'student_fields' => 'nullable|array', 'student_fields.*' => 'in:matricule,class,birth_date,term,year',
            'photo_position' => 'nullable|in:right,left', 'photo_size' => 'nullable|in:small,medium,large',
            'watermark_mode' => 'nullable|in:none,logo,image,text', 'watermark_text' => 'nullable|string|max:40',
            'watermark_opacity' => 'nullable|integer|min:3|max:30', 'watermark_size' => 'nullable|in:medium,large',
            'remove_files' => 'nullable|array', 'remove_files.*' => 'in:second_logo,signature,stamp,watermark_image',
        ],
        'notifications' => ['absence_notify' => 'nullable|in:immediate,daily,never', 'sms_sender' => 'nullable|string|max:11'],
        'notification_rules' => ['rules' => 'required|array', 'rules.*.recipients' => 'present|array', 'rules.*.recipients.*' => 'string', 'rules.*.channels' => 'present|array', 'rules.*.channels.*' => 'in:in_app,email,sms,whatsapp,push'],
        'online_payments' => ['enabled' => 'required|in:yes,no', 'environment' => 'required|in:sandbox,live', 'public_key' => 'nullable|string|max:200', 'secret_key' => 'nullable|string|max:200', 'webhook_secret' => 'nullable|string|max:200'],
        'finance' => ['currency' => 'nullable|in:XOF,XAF,GNF', 'receipt_prefix' => 'nullable|string|max:10', 'methods' => 'nullable|array', 'late_after_days' => 'nullable|integer|min:0|max:365', 'report_card_unpaid_rule' => 'nullable|in:off,warn,block', 'report_card_unpaid_days' => 'nullable|integer|min:0|max:365'],
    ];

    /** Sections de paramètres liées à un module du plan. */
    protected const SECTION_FEATURES = [
        'grading' => 'grades',
        'reports' => 'grades',
        'finance' => 'finance',
        'online_payments' => 'online_payments',
    ];

    protected function ensureModule(string $section): void
    {
        $feature = self::SECTION_FEATURES[$section] ?? null;

        abort_if($feature && ! tenant()?->hasFeature($feature), 403, 'Ce module n’est pas inclus dans le plan de l’établissement.');
    }

    public function show(string $section): JsonResponse
    {
        $this->authorize('settings.view');
        abort_unless(in_array($section, SettingDefaults::SECTIONS, true), 404);
        $this->ensureModule($section);

        return response()->json(['data' => $this->present($section, Setting::section($section))]);
    }

    public function update(Request $request, string $section): JsonResponse
    {
        $this->authorize('settings.update');
        abort_unless(isset(self::RULES[$section]), 404);
        $this->ensureModule($section);

        $values = $request->validate(self::RULES[$section]);

        if ($section === SchoolFedaPay::SECTION) {
            $values = SchoolFedaPay::prepareForStorage($values);
        }

        if ($section === 'notification_rules') {
            // Les cases « Push » de l'école font désormais foi (voir NotificationEvents::rules)
            $values['push_configured'] = true;

            $values['rules'] = array_intersect_key($values['rules'], NotificationEvents::EVENTS);

            $blocked = array_values(array_filter(['sms', 'whatsapp'], fn ($feature) => ! tenant()?->hasFeature($feature)));

            if ($blocked) {
                $values['rules'] = array_map(function ($rule) use ($blocked) {
                    $rule['channels'] = array_values(array_diff($rule['channels'] ?? [], $blocked));

                    return $rule;
                }, $values['rules']);
            }
        }

        // Images retirées (bulletin) : l'en-tête n'affiche plus rien à leur place
        foreach ($values['remove_files'] ?? [] as $file) {
            $values[$file] = null;
        }
        unset($values['remove_files']);

        foreach (['logo', 'signature', 'second_logo', 'stamp', 'watermark_image'] as $file) {
            if ($request->hasFile($file)) {
                $request->validate([$file => ['image', 'max:2048']]);
                $values[$file] = Storage::disk('public')->url($request->file($file)->store('tenants/'.tenant()->code.'/branding', 'public'));
            }
        }

        $saved = Setting::put($section, $values);
        ActivityLog::record('settings.updated', null, ['section' => $section]);

        if ($section === 'identity' && ! empty($values['name'])) {
            tenant()->update(['name' => $values['name']]);
        }

        return response()->json(['data' => $this->present($section, $saved), 'message' => 'Paramètres enregistrés.']);
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    protected function present(string $section, array $values): array
    {
        return match ($section) {
            SchoolFedaPay::SECTION => SchoolFedaPay::forDisplay($values) + ['available' => tenant()->hasFeature('online_payments')],
            'notification_rules' => ['rules' => NotificationEvents::rules(), 'catalog' => NotificationEvents::catalog(), 'sms_available' => tenant()->hasFeature('sms'), 'whatsapp_available' => tenant()->hasFeature('whatsapp')],
            default => $values,
        };
    }
}
