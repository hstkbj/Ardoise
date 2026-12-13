<?php

namespace Tests\Feature;

use App\Models\Central\Plan;
use App\Models\Tenant\User;
use App\Notifications\SchoolNotification;
use App\Notifications\SmsChannel;
use App\Notifications\WhatsAppChannel;
use App\Services\MessageQuota;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithTenantSchool;
use Tests\TestCase;

/** Quota mensuel de SMS / WhatsApp fixé par le plan de l'école. */
class MessageQuotaTest extends TestCase
{
    use InteractsWithTenantSchool, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createSchool();
        $this->inSchool(fn () => User::firstOrFail()->update(['phone' => '+22997000099']));
    }

    protected function tearDown(): void
    {
        $this->tearDownSchool();
        parent::tearDown();
    }

    protected function channelsFor(array $requested): array
    {
        return $this->inSchool(fn () => (new SchoolNotification('Titre', 'Corps', 'system', null, $requested))->via(User::firstOrFail()));
    }

    public function test_sms_stops_when_the_monthly_quota_is_reached(): void
    {
        Plan::where('id', $this->tenant->plan_id)->update(['sms_quota' => 2]);

        $this->assertContains(SmsChannel::class, $this->channelsFor(['sms']));
        $this->assertContains(SmsChannel::class, $this->channelsFor(['sms']));
        $this->assertNotContains(SmsChannel::class, $this->channelsFor(['sms', 'in_app']));
        $this->assertContains('database', $this->channelsFor(['sms', 'in_app']));

        $this->assertSame(2, app(MessageQuota::class)->used($this->tenant->fresh(), 'sms'));
    }

    public function test_whatsapp_uses_its_own_quota_and_zero_means_blocked(): void
    {
        Plan::where('id', $this->tenant->plan_id)->update(['whatsapp_quota' => 0]);
        $this->assertNotContains(WhatsAppChannel::class, $this->channelsFor(['whatsapp']));

        Plan::where('id', $this->tenant->plan_id)->update(['whatsapp_quota' => 1]);
        $this->assertContains(WhatsAppChannel::class, $this->channelsFor(['whatsapp']));
    }

    public function test_no_quota_means_unlimited(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->assertContains(SmsChannel::class, $this->channelsFor(['sms']));
        }
    }

    public function test_whatsapp_requires_the_plan_module(): void
    {
        Plan::where('id', $this->tenant->plan_id)->update(['features' => json_encode(['grades'])]);

        $this->assertNotContains(WhatsAppChannel::class, $this->channelsFor(['whatsapp']));
    }
}
