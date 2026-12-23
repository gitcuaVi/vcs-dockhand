<?php

declare(strict_types=1);

namespace Tests\Unit\CtiAuth;

use App\Services\CtiAuth\CtiInputRules;
use App\Services\CtiAuth\CtiPermissions;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class CtiPermissionsAndInputRulesTest extends TestCase
{
    #[Test]
    public function stored_permissions_override_defaults(): void
    {
        $this->assertSame(['tab.history'], CtiPermissions::resolve('cti_agent', ['tab.history']));
    }

    #[Test]
    public function unknown_role_falls_back_to_agent_defaults(): void
    {
        $this->assertSame(CtiPermissions::DEFAULTS['cti_agent'], CtiPermissions::resolve('khong_ton_tai', null));
    }

    #[Test]
    public function any_one_of_piped_permissions_is_enough(): void
    {
        $this->assertTrue(CtiPermissions::allows(['reports.view'], 'tab.history|reports.view'));
        $this->assertFalse(CtiPermissions::allows(['tab.history'], 'admin.manage_users'));
        $this->assertFalse(CtiPermissions::allows(['tab.history'], ''));
    }

    /** Finding T11 vòng 3: app tính tab.history gồm mọi quyền history.*, backend phải tính giống để vai trò cũ không phải cấp lại */
    #[Test]
    public function tab_history_includes_view_all_and_manage_ticket(): void
    {
        foreach (['history.view_all', 'history.manage_ticket'] as $permission) {
            $this->assertTrue(CtiPermissions::allows(['tab.history'], $permission));
            $this->assertTrue(CtiPermissions::allows([$permission], $permission));
            $this->assertFalse(CtiPermissions::allows(['history.view_own', 'reports.view', 'tab.reports'], $permission));
        }
    }

    #[Test]
    public function view_all_and_manage_ticket_do_not_include_each_other_or_the_whole_tab(): void
    {
        $this->assertFalse(CtiPermissions::allows(['history.view_all'], 'history.manage_ticket'));
        $this->assertFalse(CtiPermissions::allows(['history.manage_ticket'], 'history.view_all'));
        $this->assertFalse(CtiPermissions::allows(['history.view_all', 'history.manage_ticket'], 'tab.history'));
    }

    #[Test]
    public function rejects_sql_injection_in_extension_and_fake_freshdesk_domain(): void
    {
        $this->assertSame('extension', CtiInputRules::firstViolation(['extension' => "2000' OR 1=1"]));
        $this->assertSame('domain', CtiInputRules::firstViolation(['domain' => 'evil.example.com']));
        $this->assertSame('queue', CtiInputRules::firstViolation(['queue' => ['20000', ['nested']]]));
    }

    #[Test]
    public function accepts_valid_values_and_allowed_custom_domain(): void
    {
        $input = [
            'extension' => '2000',
            'phone' => '+84901234567',
            'call_uniqueid' => '1764212345.123',
            'domain' => 'support.tplus.vn',
            'queue' => ['20000', 'sales_q'],
        ];

        $this->assertNull(CtiInputRules::firstViolation($input, ['SUPPORT.TPLUS.VN']));
    }

    #[Test]
    public function strips_client_supplied_freshdesk_credentials(): void
    {
        $clean = CtiInputRules::stripClientCredentials(['api_key' => 'x', 'apiKey' => 'y', 'fd_email' => 'a@b.test']);

        $this->assertSame(['fd_email' => 'a@b.test'], $clean);
    }
}
