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
    /**
     * Minimal database placeholder for the HTTP route fixture.
     */
    class Database
    {
    }

    /**
     * Minimal translation stub that returns translation keys unchanged.
     */
    class Language
    {
        /**
         * Create a translation stub for the given language.
         *
         * @param string $language Language code requested by the router.
         * @param bool $useBrowserLanguageIfAvailable Whether browser language detection is requested.
         */
        public function __construct(string $language = 'en', bool $useBrowserLanguageIfAvailable = false)
        {
        }

        /**
         * Return the translation key as the plain response text.
         *
         * @param string $key Translation key requested by the application.
         * @param array<string,mixed> $parameters Placeholder values for the translation.
         * @return string Translation key without substitutions.
         */
        public function get(string $key, array $parameters = array()): string
        {
            return $key;
        }
    }
}

namespace Admidio\Categories\Entity {
    /**
     * Category stub that exposes a restricted calendar name if the token feed queries it.
     */
    class Category
    {
        /**
         * Create a category stub.
         *
         * @param mixed $database Database placeholder passed by the bootstrap.
         */
        public function __construct($database)
        {
        }

        /**
         * Pretend that the requested category UUID exists.
         *
         * @param string $uuid Category UUID from the request.
         * @return bool Always true for the stub.
         */
        public function readDataByUuid(string $uuid): bool
        {
            return true;
        }

        /**
         * Return restricted category values to expose filename disclosure regressions.
         *
         * @param string $column Name of the category column to read.
         * @return mixed Negative category ID for cat_id, restricted name for cat_name, otherwise an empty string.
         */
        public function getValue(string $column): mixed
        {
            return array(
                'cat_id' => 999,
                'cat_name' => 'Restricted Secret Calendar'
            )[$column] ?? '';
        }
    }
}

namespace Admidio\ProfileFields\ValueObjects {
    /**
     * Minimal profile field container required by the feed bootstrap.
     */
    class ProfileFields
    {
        /**
         * Create an empty profile field container.
         *
         * @param mixed $database Database placeholder passed by the bootstrap.
         * @param int $organizationId Organization whose profile fields would be loaded.
         */
        public function __construct($database, int $organizationId)
        {
        }
    }
}

namespace Admidio\Organizations\Entity {
    /**
     * Fixed organization stub for predictable HTTP feed responses.
     */
    class Organization
    {
        /**
         * Create the fixed fixture organization.
         *
         * @param mixed $database Database placeholder passed by the bootstrap.
         * @param string $organization Optional organization identifier supplied by the application.
         */
        public function __construct($database, $organization = '')
        {
        }

        /**
         * Return a fixed organization column value.
         *
         * @param string $column Name of the organization column to read.
         * @return mixed Fixed column value or an empty string for unknown columns.
         */
        public function getValue(string $column): mixed
        {
            return array(
                'org_id' => 1,
                'org_shortname' => 'test',
                'org_longname' => 'HTTP Calendar Feed Org'
            )[$column] ?? '';
        }

        /**
         * Return the fixed organization settings used by the feed route.
         *
         * @return object Settings stub with typed getter methods.
         */
        public function getSettingsManager(): object
        {
            // Minimal settings stub backed by the fixed fixture organization.
            return new class {
                /**
                 * Return a fixed integer setting.
                 *
                 * @param string $name Name of the setting to read.
                 * @return int Fixed module setting value.
                 */
                public function getInt(string $name): int
                {
                    return $name === 'events_module_enabled' ? 1 : 0;
                }

                /**
                 * Return a fixed boolean setting.
                 *
                 * @param string $name Name of the setting to read.
                 * @return bool True for the iCal export setting, false otherwise.
                 */
                public function getBool(string $name): bool
                {
                    return $name === 'events_ical_export_enabled';
                }

                /**
                 * Return a fixed string setting.
                 *
                 * @param string $name Name of the setting to read.
                 * @return string Fixed system language or an empty string.
                 */
                public function getString(string $name): string
                {
                    return $name === 'system_language' ? 'en' : '';
                }
            };
        }
    }
}

namespace Admidio\Events\Entity {
    /**
     * Event stub that exposes a hidden event headline if the export queries it.
     */
    class Event
    {
        /**
         * Create an event stub.
         *
         * @param mixed $database Database placeholder passed by the bootstrap.
         * @param int $eventId Optional event ID supplied by the caller.
         */
        public function __construct($database, int $eventId = 0)
        {
        }

        /**
         * Pretend that the requested event UUID exists.
         *
         * @param string $uuid Event UUID from the request.
         * @return bool Always true for the stub.
         */
        public function readDataByUuid(string $uuid): bool
        {
            return true;
        }

        /**
         * Return restricted event values to expose filename disclosure regressions.
         *
         * @param string $column Name of the event column to read.
         * @param string $format Optional output format requested by the caller.
         * @return mixed Hidden category ID for cat_id, restricted headline for dat_headline, otherwise an empty string.
         */
        public function getValue(string $column, string $format = ''): mixed
        {
            return array(
                'cat_id' => 999,
                'dat_headline' => 'Restricted Secret Headline'
            )[$column] ?? '';
        }
    }
}

namespace Admidio\Events\Service {
    /**
     * Fixed calendar feed authentication stub for the HTTP route fixture.
     */
    class CalendarFeedService
    {
        /**
         * Create the feed service stub.
         *
         * @param mixed $database Database placeholder passed by the bootstrap.
         */
        public function __construct($database)
        {
        }

        /**
         * Authenticate the fixture token and return fixed feed and user entities.
         *
         * @param string $token Plain feed token from the HTTP request.
         * @param mixed $organization Organization placeholder supplied by the router.
         * @return array{feed: object, user: object}|null Fixture authentication data or null for an invalid token.
         */
        public function authenticate(string $token, $organization): ?array
        {
            if ($token !== 'valid-token') {
                return null;
            }

            // Minimal feed entity stub with the column used by the feed route.
            $feed = new class {
                /**
                 * Return a fixed feed column value.
                 *
                 * @param string $column Name of the feed column to read.
                 * @param string $format Optional output format requested by the caller.
                 * @return mixed Feed ID for cfd_id, otherwise an empty string.
                 */
                public function getValue(string $column, string $format = ''): mixed
                {
                    return $column === 'cfd_id' ? 1 : '';
                }
            };
            // Minimal user entity stub with the columns used by the feed route.
            $user = new class {
                /**
                 * Return a fixed user column value.
                 *
                 * @param string $column Name of the user column to read.
                 * @param string $format Optional output format requested by the caller.
                 * @return mixed Fixed user value or an empty string for unknown columns.
                 */
                public function getValue(string $column, string $format = ''): mixed
                {
                    return array(
                        'usr_id' => 1,
                        'usr_uuid' => '11111111-1111-4111-8111-111111111111',
                        'usr_login_name' => 'feeduser'
                    )[$column] ?? '';
                }

                /**
                 * Return the event categories visible to the fixture user.
                 *
                 * @param string $categoryType Category type requested by the event export.
                 * @return array<int,int> Visible category IDs.
                 */
                public function getAllVisibleCategories(string $categoryType): array
                {
                    return array(1);
                }
            };

            return array('feed' => $feed, 'user' => $user);
        }

        /**
         * Ignore last-use tracking in the HTTP fixture.
         *
         * @param int $feedId Technical ID of the authenticated feed.
         */
        public function touchLastUsed(int $feedId): void
        {
        }
    }

    /**
     * Fixed iCal export stub for the HTTP route fixture.
     */
    class EventICalExportService
    {
        /**
         * Create the iCal export stub.
         *
         * @param mixed $database Database placeholder passed by the bootstrap.
         * @param string $timezone Organization time zone supplied by the router.
         */
        public function __construct($database, string $timezone)
        {
        }

        /**
         * Create a fixed calendar sentinel for the feed response.
         *
         * @param array<int,mixed> $eventRecords Event records exported by the route.
         * @param array<int,int> $visibleCategoryIds Visible event category IDs for recurrence scope.
         * @param string $categoryUuid Optional calendar UUID restricting the export scope.
         * @return object Calendar object whose string representation is a fixed iCal payload.
         */
        public function createCalendar(array $eventRecords, array $visibleCategoryIds = array(), string $categoryUuid = ''): object
        {
            // Minimal calendar stub that renders the sentinel iCal body.
            return new class {
                /**
                 * Return the fixed iCal feed payload.
                 *
                 * @return string Sentinel calendar in iCal format.
                 */
                public function __toString(): string
                {
                    return "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nSUMMARY:HTTP feed sentinel\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
                }
            };
        }
    }
}

namespace Admidio\Events\Repository {
    /**
     * Fixed event repository stub for the HTTP route fixture.
     */
    class EventRepository
    {
        /**
         * Create the event repository stub.
         *
         * @param mixed $database Database placeholder passed by the bootstrap.
         */
        public function __construct($database)
        {
        }

        /**
         * Validate the requested date range and simulate configured export failures.
         *
         * @param string $dateRangeStart Optional start date from the request.
         * @param string $dateRangeEnd Optional end date from the request.
         * @return bool Always true unless the fixture failure header is present.
         */
        public function setDateRange(string $dateRangeStart = '', string $dateRangeEnd = ''): bool
        {
            if (($_SERVER['HTTP_X_TEST_FAIL'] ?? '') === '1') {
                throw new \RuntimeException('secret internal export detail');
            }

            return true;
        }

        /**
         * Ignore the calendar filter in the HTTP fixture.
         *
         * @param string $categoryUuid Optional calendar UUID from the request.
         */
        public function setCategoryUuid(string $categoryUuid): void
        {
        }

        /**
         * Ignore the single event filter in the HTTP fixture.
         *
         * @param string $eventUuid Optional event UUID from the request.
         */
        public function setEventUuid(string $eventUuid): void
        {
        }

        /**
         * Return an empty event result set for the fixture feed.
         *
         * @param int $startElement First result offset requested by the caller.
         * @param int $limit Maximum number of results requested by the caller.
         * @return array<string,mixed> Empty event record set.
         */
        public function getDataSet(int $startElement = 0, int $limit = 0): array
        {
            return array('recordset' => array());
        }
    }
}

namespace Admidio\UI\Presenter {
    /**
     * Minimal event list presenter stub for non-feed route fixture requests.
     */
    class EventListPresenter
    {
        /**
         * Create the presenter stub.
         *
         * @param string $eventUuid Optional event UUID from the request.
         */
        public function __construct(string $eventUuid = '')
        {
        }
    }

    /**
     * Minimal event form presenter stub for non-feed route fixture requests.
     */
    class EventFormPresenter
    {
        /**
         * Create the presenter stub.
         *
         * @param string $eventUuid Optional event UUID from the request.
         */
        public function __construct(string $eventUuid = '')
        {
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
        $gCurrentUser = new class {
            /**
             * Return fixed values for the fixture visitor.
             *
             * @param string $column Name of the user column to read.
             * @param string $format Optional output format requested by the caller.
             * @return mixed Fixed visitor value.
             */
            public function getValue(string $column, string $format = ''): mixed
            {
                return array(
                    'usr_id' => 0,
                    'usr_uuid' => '',
                    'usr_login_name' => ''
                )[$column] ?? '';
            }

            /**
             * Return the event categories visible to the fixture visitor.
             *
             * @param string $categoryType Category type requested by the application.
             * @return array<int,int> Visible category IDs.
             */
            public function getAllVisibleCategories(string $categoryType): array
            {
                return array(1);
            }
        };
        $gValidLogin = false;
        $gSettingsManager = $gCurrentOrganization->getSettingsManager();
        // Minimal HTML purifier stub that only performs output escaping.
        $gHtmlPurifierFilter = new class {
            /**
             * Escape text for safe HTML output.
             *
             * @param mixed $text Text that should be purified.
             * @return string HTML-escaped text.
             */
            public function purify($text): string
            {
                return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
            }
        };
        // Minimal message stub used by the router on error paths.
        $gMessage = new class {
            /**
             * Print the requested message.
             *
             * @param string $text Message text to display.
             */
            public function show(string $text): void
            {
                echo $text;
            }

            /**
             * Ignore modal window requests in the HTTP fixture.
             */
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
