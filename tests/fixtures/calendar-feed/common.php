<?php
/**
 * Isolated bootstrap for HTTP tests of the unmodified events.php router.
 *
 * The production parameter validation, feed router, real CalendarFeedAuthService and the
 * header logic of EventService run here. Only database-backed collaborators are replaced;
 * authentication against real records and event visibility are covered by
 * CalendarFeedServiceTest.
 */

namespace Admidio\Infrastructure {
    class Database
    {
    }

    class Language
    {
        public function __construct(string $language = 'en', bool $useBrowserLanguageIfAvailable = false)
        {
        }

        public function get(string $key, array $parameters = array()): string
        {
            return $key;
        }
    }
}

namespace Admidio\ProfileFields\ValueObjects {
    class ProfileFields
    {
        public function __construct($database, int $organizationId)
        {
        }
    }
}

namespace Admidio\Organizations\Entity {
    class Organization
    {
        public function __construct($database, $organization = '')
        {
        }

        public function getValue(string $column): mixed
        {
            return array(
                'org_id' => 1,
                'org_shortname' => 'test',
                'org_longname' => 'HTTP Calendar Feed Org'
            )[$column] ?? '';
        }

        public function getSettingsManager(): object
        {
            return new class {
                public function getInt(string $name): int
                {
                    return $name === 'events_module_enabled' ? 1 : 0;
                }

                public function getBool(string $name): bool
                {
                    return $name === 'events_ical_export_enabled';
                }

                public function getString(string $name): string
                {
                    return $name === 'system_language' ? 'en' : '';
                }
            };
        }
    }
}

namespace Admidio\Events\Service {
    class CalendarFeedService
    {
        public function __construct($database)
        {
        }

        public function authenticate(string $token, $organization): ?array
        {
            if ($token !== 'valid-token') {
                return null;
            }

            $feed = new class {
                public function getValue(string $column, string $format = ''): mixed
                {
                    return $column === 'cfd_id' ? 1 : '';
                }
            };
            $user = new class {
                public function getValue(string $column, string $format = ''): mixed
                {
                    return array(
                        'usr_id' => 1,
                        'usr_uuid' => '11111111-1111-4111-8111-111111111111',
                        'usr_login_name' => 'feeduser'
                    )[$column] ?? '';
                }
            };

            return array('feed' => $feed, 'user' => $user);
        }

        public function touchLastUsed(int $feedId): void
        {
        }
    }

    class EventICalExportService
    {
        public function __construct($database, string $timezone)
        {
        }

        public function createCalendar(array $eventRecords): object
        {
            return new class {
                public function __toString(): string
                {
                    return "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nSUMMARY:HTTP feed sentinel\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
                }
            };
        }
    }
}

namespace Admidio\Events\Repository {
    class EventRepository
    {
        public function __construct($database)
        {
        }

        public function setDateRange(string $dateRangeStart = '', string $dateRangeEnd = ''): bool
        {
            if (($_SERVER['HTTP_X_TEST_FAIL'] ?? '') === '1') {
                throw new \RuntimeException('secret internal export detail');
            }

            return true;
        }

        public function setCategoryUuid(string $categoryUuid): void
        {
        }

        public function getDataSet(int $startElement = 0, int $limit = 0): array
        {
            return array('recordset' => array());
        }
    }
}

namespace {
    $root = getenv('ADMIDIO_CALENDAR_FEED_HTTP_TEST_ROOT');
    try {
        // The PHP built-in server changes into the document root, while the test constants
        // resolve TEST_FILES_PATH relative to the Admidio checkout.
        chdir($root);
        require $root . '/vendor/autoload.php';
        require $root . '/tests/constants.php';
        require $root . '/system/bootstrap/function.php';

        if (($_GET['_test_https'] ?? '') === 'on') {
            $_SERVER['HTTPS'] = 'on';
        }
        if (($_GET['_test_scheme'] ?? '') === 'https') {
            $_SERVER['REQUEST_SCHEME'] = 'https';
        }
        if (($_GET['_test_port'] ?? '') === '443') {
            $_SERVER['SERVER_PORT'] = '443';
        }

        $gDb = new \Admidio\Infrastructure\Database();
        $gDebug = false;
        $gTimezone = 'UTC';
        $gLogger = new \Psr\Log\NullLogger();
        $gL10n = new \Admidio\Infrastructure\Language('en');
        $gProfileFields = new \Admidio\ProfileFields\ValueObjects\ProfileFields($gDb, 1);
        $gCurrentOrganization = new \Admidio\Organizations\Entity\Organization($gDb);
        $gCurrentOrgId = 1;
        $gCurrentUserId = 0;
        $gCurrentUserUUID = '';
        $gCurrentUser = null;
        $gValidLogin = false;
        $gSettingsManager = $gCurrentOrganization->getSettingsManager();
        $gHtmlPurifierFilter = new class {
            public function purify($text): string
            {
                return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
            }
        };
        $gMessage = new class {
            public function show(string $text): void
            {
                echo $text;
            }

            public function showInModalWindow(): void
            {
            }
        };
    } catch (\Throwable $bootstrapError) {
        error_log('Calendar feed HTTP fixture bootstrap failed: ' . $bootstrapError);
        http_response_code(500);
        exit('fixture bootstrap failed: ' . $bootstrapError->getMessage());
    }
}
