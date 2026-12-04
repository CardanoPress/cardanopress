<?php

/**
 * @package ThemePlate
 */

namespace Tests\Integration;

use PBWebDev\CardanoPress\Application;
use PBWebDev\CardanoPress\Installer;
use Tests\LoadDependencies;
use WP_UnitTestCase;

class InstallerTest extends WP_UnitTestCase
{
    use LoadDependencies;

    public function setUp(): void
    {
        parent::setUp();
        $this->loadDependencies();

        if (! defined('CARDANOPRESS_FILE')) {
            define('CARDANOPRESS_FILE', dirname(__DIR__, 2) . '/cardanopress.php');
        }
    }

    private function shutdownNotice(string $phpVersion, string $role = 'administrator', bool $dismissed = false): string
    {
        $userId = self::factory()->user->create(['role' => $role]);
        assert(is_int($userId));

        wp_set_current_user($userId);

        $application = new Application(CARDANOPRESS_FILE);

        // The notices read the profile the application caches for the request.
        $application->userProfile()->dismissNotice('blockfrost', ! $dismissed);

        $installer = new class ($application) extends Installer {
            public string $phpVersion;

            protected function phpVersion(): string
            {
                return $this->phpVersion;
            }
        };
        $installer->phpVersion = $phpVersion;

        ob_start();
        $installer->noticeBlockfrostShutdown();

        return (string) ob_get_clean();
    }

    public function test_shutdown_notice_names_the_dates_and_the_next_requirements(): void
    {
        $notice = $this->shutdownNotice('7.4.33');

        $this->assertStringContainsString('December 15, 2026', $notice);
        $this->assertStringContainsString('December 30, 2026', $notice);
        $this->assertStringContainsString('January 31, 2027', $notice);
        $this->assertStringContainsString('Demeter', $notice);
        $this->assertStringContainsString('PHP 8.2', $notice);
        $this->assertStringContainsString('7.4.33', $notice);
    }

    /** @return array<string, array{string, bool}> */
    public function for_php_version(): array
    {
        return [
            '7.4' => ['7.4.33', false],
            'last 8.1' => ['8.1.99', false],
            'first 8.2' => ['8.2.0', true],
            'later 8.x' => ['8.3.14', true],
        ];
    }

    /** @dataProvider for_php_version */
    public function test_shutdown_notice_is_dismissible_only_from_php_8_2(string $phpVersion, bool $dismissible): void
    {
        $notice = $this->shutdownNotice($phpVersion);

        $this->assertNotSame('', $notice);
        $this->assertSame($dismissible, false !== strpos($notice, 'is-dismissible'));
        $this->assertSame($dismissible, '' === $this->shutdownNotice($phpVersion, 'administrator', true));
    }

    public function test_shutdown_notice_is_only_for_administrators(): void
    {
        $this->assertSame('', $this->shutdownNotice('7.4.33', 'subscriber'));
    }
}
