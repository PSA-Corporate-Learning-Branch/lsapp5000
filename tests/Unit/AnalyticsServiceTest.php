<?php

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;
use PDO;

require_once __DIR__ . '/../../includes/analytics_service.php';

/**
 * Tests for the front-end analytics engine (includes/analytics_service.php, #424).
 *
 * The parser/classifier/attribution layer is pure — fed real IIS W3C log
 * lines (field layout and samples taken from the production NonSSO site,
 * with the session-cookie field intact so the test proves it is discarded).
 * The ingest tests run the resumable runner end-to-end over a temp log
 * directory into an in-memory analytics database.
 */
class AnalyticsServiceTest extends TestCase
{
    private const FIELDS_LINE = '#Fields: date time s-sitename s-computername s-ip cs-method cs-uri-stem cs-uri-query s-port cs-username c-ip cs-version cs(User-Agent) cs(Cookie) cs(Referer) cs-host sc-status sc-substatus sc-win32-status sc-bytes cs-bytes time-taken';

    // A page hit with a real (truncated) PeopleSoft cookie jar in cs(Cookie).
    private const LINE_PAGE = '2026-08-15 17:16:17 W3SVC4 Kepler 142.34.143.247 GET /coaching-essentials/home.html - 443 - 142.26.26.64 HTTP/2.0 Mozilla/5.0+(Windows+NT+10.0;+Win64;+x64)+AppleWebKit/537.36+(KHTML,+like+Gecko)+Chrome/151.0.0.0+Safari/537.36 gbclmpweb1-8100-PORTAL-PSJSESSIONID=TNwGatE4qnyVSuTFH2gnvqlqkyN234Rh!326764830;+PS_TOKEN=pgAAAAQDAgEBAAAAvAIAAAAAAAAsAAAABABTaGRyAk4Acwg4AC4AMQAwABRoWbjSpoTn3auLVil4hdL7NNBaiGYAAAAFAFNkYXRhWnicHYpLDkBAFATLEOu5CGGM39IvLBDhKK7ncDrzFlXdL/0CSWyiSP4M4ezDzcDCzMPERrpwsmJXRvWdg0uLGe8ocDRkcieW1CFX5Mo+sBc7udWu148fwjkMJw==;+SMSESSION=cEv5ptz3VULLojomVxWR1MVkBb2vFlfwXKucZhDfuusdjwIY96HNimvY88lN9rA5ybATgRPSI0gxnnFu19AU4suSaTjr1GVmnzdO6Amkjacn9npvUrVC4CaHmwyUVLqhKjZCvSNG https://learning.gov.bc.ca/ learn.bcpublicservice.gov.bc.ca 200 0 0 17662 3490 1109';
    private const LINE_CSS = '2026-08-15 17:16:17 W3SVC4 Kepler 142.34.143.247 GET /coaching-essentials/css/coaching-essentials.css - 443 - 142.26.26.64 HTTP/2.0 Mozilla/5.0+(Windows+NT+10.0;+Win64;+x64)+AppleWebKit/537.36 - https://learn.bcpublicservice.gov.bc.ca/coaching-essentials/home.html learn.bcpublicservice.gov.bc.ca 200 0 0 16047 3378 15';
    private const LINE_404 = '2026-08-15 07:15:17 W3SVC4 Kepler 142.34.143.247 GET /WhatisSTIIP/ - 443 - 85.254.30.14 HTTP/1.1 Mozilla/5.0+(Windows+NT+10.0;+Win64;+x64)+AppleWebKit/537.36+(KHTML,+like+Gecko)+Chrome/149.0.0.0+Safari/537.36+Edg/149.0.0.0 - - learn.bcpublicservice.gov.bc.ca 404 0 2 1551 622 1281';
    private const LINE_GOOGLEBOT = '2026-08-15 08:45:26 W3SVC4 Kepler 142.34.143.247 GET /Health/eSeries_Module7/story.html - 443 - 34.152.50.68 HTTP/1.1 Mozilla/5.0+(Linux;+Android+6.0.1;+Nexus+5X+Build/MMB29P)+AppleWebKit/537.36+(KHTML,+like+Gecko)+Chrome/150.0.7871.186+Mobile+Safari/537.36+(compatible;+Googlebot/2.1;++http://www.google.com/bot.html) - - learn.bcpublicservice.gov.bc.ca 304 0 0 310 592 78';
    private const LINE_EXCHANGE = '2026-08-15 08:05:06 W3SVC4 Kepler 142.34.143.247 GET /lsapp/ical/feed.php t=1dd3df1db1aa6d8013db881e1bd96bf367cabee3b31e1d1831595c87086d0310 443 - 40.104.141.189 HTTP/1.1 Microsoft+Exchange+(Windows+NT+10.0;+Win64;+x64) - - learn.bcpublicservice.gov.bc.ca 200 0 0 74132 242 296';
    private const LINE_JSON_NOUA = '2026-08-15 14:21:24 W3SVC4 Kepler 142.34.143.247 GET /learning-hub/publish/bcps-corporate-learning-courses.json - 443 - 142.34.194.124 HTTP/1.1 - - - learn.bcpublicservice.gov.bc.ca 200 0 0 326372 133 1093';
    private const LINE_DOCX = '2026-08-15 16:39:15 W3SVC4 Kepler 142.34.143.247 GET /embc/Resources/VRS_steps.docx - 443 - 142.34.194.9 HTTP/1.1 Mozilla/5.0+(Windows+NT+10.0;+Win64;+x64)+AppleWebKit/537.36+(KHTML,+like+Gecko)+Chrome/150.0.0.0+Safari/537.36 - - learn.bcpublicservice.gov.bc.ca 200 0 0 17412 538 156';
    // An intranet-style authenticated hit (cs-username set), late in the UTC day so date_local rolls back.
    private const LINE_AUTH = '2026-08-16 03:10:00 W3SVC1 Kepler 142.34.143.247 GET /learning/hiring/courses/cert/index.html - 443 IDIR\\AHaggett 142.26.26.64 HTTP/2.0 Mozilla/5.0+(Windows+NT+10.0;+Win64;+x64)+AppleWebKit/537.36 - https://gww.bcpublicservice.gov.bc.ca/learning/hiring/ gww.bcpublicservice.gov.bc.ca 200 0 0 17662 3490 1109';
    // A beacon hit: the collector path with the tracked page in u=.
    private const LINE_BEACON = '2026-08-15 18:00:00 W3SVC1 Kepler 142.34.143.247 GET /lsapp/analytics/collect.php u=https%3A%2F%2Flearning.gov.bc.ca%2Fpsc%2Fcourse%2Findex.html%3Fx%3D1&r=https%3A%2F%2Fexample.org%2Ffrom&t=My%20Course%20Page&s=ITEM-77&_=123 443 IDIR\\jdoe 142.26.26.64 HTTP/2.0 Mozilla/5.0+(Windows+NT+10.0;+Win64;+x64) - https://learning.gov.bc.ca/ gww.bcpublicservice.gov.bc.ca 200 0 0 43 500 3';

    private const SOURCE_PUBLIC = [
        'label' => 'Public (NonSSO)',
        'host' => 'learn.bcpublicservice.gov.bc.ca',
        'log_dir' => '',
        'authenticated' => false,
    ];
    private const SOURCE_INTRANET = [
        'label' => 'Learning (Intranet)',
        'host' => 'gww.bcpublicservice.gov.bc.ca',
        'log_dir' => '',
        'authenticated' => true,
    ];

    /** @var list<string> */
    private array $tempDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $dir) {
            $this->rmrf($dir);
        }
        parent::tearDown();
    }

    // ----- helpers -------------------------------------------------------

    private function fields(): array
    {
        return analyticsParseFieldsDirective(self::FIELDS_LINE);
    }

    private function opts(array $overrides = []): array
    {
        return array_replace(analyticsDefaultOptions(), [
            'collector_paths' => ['/lsapp/analytics/collect.php'],
            'ignore_path_prefixes' => ['/lsapp/'],
        ], $overrides);
    }

    private function memDb(): PDO
    {
        $db = new PDO('sqlite::memory:');
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        analyticsEnsureSchema($db);
        return $db;
    }

    /** Minimal main-DB shape the rule deriver reads. */
    private function mainDb(): PDO
    {
        $db = new PDO('sqlite::memory:');
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $db->exec("CREATE TABLE courses (
            course_id TEXT PRIMARY KEY, course_name TEXT, status TEXT,
            path_live TEXT, legacy_content_folder TEXT, legacy_content_source TEXT,
            course_name_slug TEXT, repository_url TEXT, repo_publish_target TEXT, repo_published_at TEXT
        )");
        $db->exec("CREATE TABLE link_types (id INTEGER PRIMARY KEY, name TEXT)");
        $db->exec("CREATE TABLE courses_links (id INTEGER PRIMARY KEY, course_id TEXT, url TEXT, link_type_id INTEGER)");
        return $db;
    }

    private function tempDir(): string
    {
        $dir = sys_get_temp_dir() . '/analytics_test_' . uniqid();
        mkdir($dir, 0777, true);
        $this->tempDirs[] = $dir;
        return $dir;
    }

    private function rmrf(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $f) {
            if ($f === '.' || $f === '..') {
                continue;
            }
            $p = $dir . '/' . $f;
            is_dir($p) ? $this->rmrf($p) : @unlink($p);
        }
        @rmdir($dir);
    }

    private function writeLog(string $dir, string $name, array $lines, bool $trailingNewline = true): string
    {
        $path = $dir . '/' . $name;
        $body = "#Software: Microsoft Internet Information Services 10.0\n#Version: 1.0\n#Date: 2026-08-15 07:15:17\n"
            . self::FIELDS_LINE . "\n" . implode("\n", $lines) . ($trailingNewline ? "\n" : '');
        file_put_contents($path, $body);
        return $path;
    }

    private function aliases(): array
    {
        return [
            ['match' => 'https://gww.bcpublicservice.gov.bc.ca/', 'host' => 'gww.bcpublicservice.gov.bc.ca', 'base' => '/'],
            ['match' => 'https://learn.bcpublicservice.gov.bc.ca/', 'host' => 'learn.bcpublicservice.gov.bc.ca', 'base' => '/'],
            ['match' => '\\\\kepler.dmz\\Learning\\', 'host' => 'gww.bcpublicservice.gov.bc.ca', 'base' => '/learning/'],
            ['match' => 'E:/WebSites/Prod/BCPSA/Intranet/wwwroot/Learning/', 'host' => 'gww.bcpublicservice.gov.bc.ca', 'base' => '/learning/'],
            ['match' => 'E:/WebSites/NonSSOLearning/', 'host' => 'learn.bcpublicservice.gov.bc.ca', 'base' => '/'],
        ];
    }

    // ----- directive + line parsing --------------------------------------

    public function testParseFieldsDirectiveReturnsOrderedFieldNames(): void
    {
        $fields = $this->fields();
        $this->assertSame('date', $fields[0]);
        $this->assertSame('cs-uri-stem', $fields[6]);
        $this->assertSame('cs(Cookie)', $fields[13]);
        $this->assertSame('time-taken', $fields[21]);
        $this->assertCount(22, $fields);
        $this->assertSame([], analyticsParseFieldsDirective('#Software: Microsoft Internet Information Services 10.0'));
    }

    public function testParseLogLineMapsFieldsAndNeverEmitsCookieOrClientIp(): void
    {
        $row = analyticsParseLogLine(self::LINE_PAGE, $this->fields());
        $this->assertNotNull($row);
        $this->assertSame('2026-08-15', $row['date']);
        $this->assertSame('17:16:17', $row['time']);
        $this->assertSame('GET', $row['cs-method']);
        $this->assertSame('/coaching-essentials/home.html', $row['cs-uri-stem']);
        $this->assertNull($row['cs-uri-query'], "'-' means empty");
        $this->assertNull($row['cs-username']);
        $this->assertSame('learn.bcpublicservice.gov.bc.ca', $row['cs-host']);
        $this->assertSame('200', $row['sc-status']);
        $this->assertSame('https://learning.gov.bc.ca/', $row['cs(Referer)']);
        $this->assertStringContainsString('Chrome/151.0.0.0', $row['cs(User-Agent)']);
        $this->assertStringNotContainsString('+', $row['cs(User-Agent)'], 'IIS + for space is undone');
        // Session cookies and client IPs are never surfaced by the parser — no
        // later layer can accidentally persist them.
        $this->assertArrayNotHasKey('cs(Cookie)', $row);
        $this->assertArrayNotHasKey('c-ip', $row);
        $this->assertStringNotContainsString('SMSESSION', json_encode($row));
    }

    public function testParseLogLineRejectsMalformedAndDirectiveLines(): void
    {
        $this->assertNull(analyticsParseLogLine(self::FIELDS_LINE, $this->fields()));
        $this->assertNull(analyticsParseLogLine('2026-08-15 17:16:17 W3SVC4 too short', $this->fields()));
        $this->assertNull(analyticsParseLogLine('', $this->fields()));
        $this->assertNull(analyticsParseLogLine(self::LINE_PAGE, []), 'no #Fields seen yet');
    }

    // ----- normalization / classification ---------------------------------

    public function testNormalizePath(): void
    {
        $this->assertSame('/coaching-essentials/', analyticsNormalizePath('/Coaching-Essentials/index.html'));
        $this->assertSame('/coaching-essentials/', analyticsNormalizePath('/coaching-essentials/Default.aspx'));
        $this->assertSame('/a/b/', analyticsNormalizePath('//a///b/'));
        $this->assertSame('/a/my file.pdf', analyticsNormalizePath('/a/My%20File.pdf'));
        $this->assertSame('/a/my file.pdf', analyticsNormalizePath('/a/My+File.pdf'));
        $this->assertSame('/', analyticsNormalizePath(''));
        $this->assertSame('/', analyticsNormalizePath('/index.htm'));
        $this->assertSame('/x/story.html', analyticsNormalizePath('/x/story.html'));
    }

    public function testClassifyPath(): void
    {
        $o = $this->opts();
        $this->assertSame('page', analyticsClassifyPath('/coaching-essentials/', $o));
        $this->assertSame('page', analyticsClassifyPath('/x/story.html', $o));
        $this->assertSame('page', analyticsClassifyPath('/x/page.aspx', $o));
        $this->assertSame('page', analyticsClassifyPath('/x/noext', $o));
        $this->assertSame('download', analyticsClassifyPath('/embc/resources/vrs_steps.docx', $o));
        $this->assertSame('download', analyticsClassifyPath('/x/guide.pdf', $o));
        $this->assertSame('download', analyticsClassifyPath('/x/video.mp4', $o));
        $this->assertSame('asset', analyticsClassifyPath('/x/site.css', $o));
        $this->assertSame('asset', analyticsClassifyPath('/x/app.js', $o));
        $this->assertSame('asset', analyticsClassifyPath('/x/logo.png', $o));
        $this->assertSame('asset', analyticsClassifyPath('/x/data.json', $o));
        $this->assertSame('asset', analyticsClassifyPath('/robots.txt', $o));
    }

    public function testIsBot(): void
    {
        $o = $this->opts();
        $this->assertTrue(analyticsIsBot('Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)', $o));
        $this->assertTrue(analyticsIsBot('Microsoft Exchange (Windows NT 10.0; Win64; x64)', $o));
        $this->assertTrue(analyticsIsBot(null, $o), 'no UA at all is machine traffic');
        $this->assertTrue(analyticsIsBot('python-requests/2.31', $o));
        $this->assertFalse(analyticsIsBot('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/151.0.0.0 Safari/537.36 Edg/151.0.0.0', $o));
    }

    public function testNormalizeUsernameAndVisitorKey(): void
    {
        $this->assertNull(analyticsNormalizeUsername(null));
        $this->assertNull(analyticsNormalizeUsername('-'));
        $this->assertSame('idir\\ahaggett', analyticsNormalizeUsername('IDIR\\AHaggett'));
        $this->assertSame('idir\\ahaggett', analyticsNormalizeUsername('idir\\ahaggett'));
        $this->assertSame('ahaggett', analyticsNormalizeUsername('AHAGGETT'));

        $k1 = analyticsVisitorKey('pepper-a', 'IDIR\\AHaggett');
        $k2 = analyticsVisitorKey('pepper-a', 'idir\\ahaggett');
        $k3 = analyticsVisitorKey('pepper-b', 'idir\\ahaggett');
        $this->assertNotNull($k1);
        $this->assertSame(64, strlen($k1));
        $this->assertSame($k1, $k2, 'case-insensitive identity');
        $this->assertNotSame($k1, $k3, 'pepper rotation orphans old keys');
        $this->assertNull(analyticsVisitorKey('pepper-a', '-'));
        $this->assertNull(analyticsVisitorKey('pepper-a', null));
    }

    public function testIdirFromUsername(): void
    {
        $this->assertSame('ahaggett', analyticsIdirFromUsername('idir\\ahaggett'));
        $this->assertNull(analyticsIdirFromUsername('bcgov\\svc-sync'));
        $this->assertNull(analyticsIdirFromUsername('ahaggett'), 'domain-less names are not assumed to be IDIRs');
        $this->assertNull(analyticsIdirFromUsername(null));
    }

    // ----- hit building ---------------------------------------------------

    public function testBuildHitKeepsPageAndDerivesHostDateAndReferrer(): void
    {
        $row = analyticsParseLogLine(self::LINE_PAGE, $this->fields());
        $r = analyticsBuildHit($row, 'public', self::SOURCE_PUBLIC, $this->opts(), 'pep');
        $this->assertArrayHasKey('hit', $r, json_encode($r));
        $h = $r['hit'];
        $this->assertSame('public', $h['source']);
        $this->assertSame('log', $h['via']);
        $this->assertSame('2026-08-15 17:16:17', $h['ts_utc']);
        $this->assertSame('2026-08-15', $h['date_local']);
        $this->assertSame('learn.bcpublicservice.gov.bc.ca', $h['host']);
        $this->assertSame('/coaching-essentials/home.html', $h['path']);
        $this->assertSame('page', $h['hit_type']);
        $this->assertSame(200, $h['status']);
        $this->assertSame('learning.gov.bc.ca', $h['referrer_host']);
        $this->assertNull($h['referrer_path'], 'external referrers keep the host only');
        $this->assertNull($h['visitor_key']);
        $this->assertNull($h['username']);
        $this->assertArrayNotHasKey('cookie', $h);
    }

    public function testBuildHitLocalDateRollsBackAcrossUtcMidnightAndKeysAuthenticatedVisitors(): void
    {
        $row = analyticsParseLogLine(self::LINE_AUTH, $this->fields());
        $r = analyticsBuildHit($row, 'intranet', self::SOURCE_INTRANET, $this->opts(), 'pep');
        $h = $r['hit'];
        $this->assertSame('2026-08-16 03:10:00', $h['ts_utc']);
        $this->assertSame('2026-08-15', $h['date_local'], '03:10 UTC is the previous evening in Vancouver');
        $this->assertSame('/learning/hiring/courses/cert/', $h['path'], 'index.html folds into the folder');
        $this->assertSame(analyticsVisitorKey('pep', 'idir\\ahaggett'), $h['visitor_key']);
        $this->assertSame('idir\\ahaggett', $h['username'], 'plaintext rides along for the visitors upsert only');
        $this->assertSame('gww.bcpublicservice.gov.bc.ca', $h['referrer_host']);
        $this->assertNull($h['referrer_path'], 'Referrer paths are not collected');
    }

    public function testBuildHitUsesSourceHostWhenLogHasNoHostField(): void
    {
        $fields = analyticsParseFieldsDirective('#Fields: date time cs-method cs-uri-stem cs-uri-query cs-username sc-status cs(User-Agent)');
        $row = analyticsParseLogLine('2026-08-15 17:16:17 GET /Coaching-Essentials/Home.html - - 200 Mozilla/5.0+(Windows)', $fields);
        $r = analyticsBuildHit($row, 'public', self::SOURCE_PUBLIC, $this->opts(), 'pep');
        $this->assertSame('learn.bcpublicservice.gov.bc.ca', $r['hit']['host']);
        $this->assertSame('/coaching-essentials/home.html', $r['hit']['path']);
        $this->assertNull($r['hit']['referrer_host']);
    }

    public function testBuildHitDropReasons(): void
    {
        $f = $this->fields();
        $o = $this->opts();
        $drop = fn(string $line) => analyticsBuildHit(analyticsParseLogLine($line, $f), 'public', self::SOURCE_PUBLIC, $o, 'pep')['drop'] ?? null;

        $this->assertSame('asset', $drop(self::LINE_CSS));
        $this->assertSame('status', $drop(self::LINE_404));
        $this->assertSame('bot', $drop(self::LINE_GOOGLEBOT));
        $this->assertSame('ignored', $drop(self::LINE_EXCHANGE), '/lsapp/ prefix is ignored before the UA is even considered');
        $this->assertSame('bot', $drop(self::LINE_JSON_NOUA) === 'asset' ? 'bot' : $drop(self::LINE_JSON_NOUA), 'json/no-UA is dropped either way');

        $post = str_replace(' GET ', ' POST ', self::LINE_PAGE);
        $this->assertSame('method', $drop($post));

        $head = str_replace(' GET ', ' HEAD ', self::LINE_PAGE);
        $this->assertSame('method', $drop($head));
    }

    public function testBuildHitCountsDownloadsAsTheirOwnType(): void
    {
        $row = analyticsParseLogLine(self::LINE_DOCX, $this->fields());
        $r = analyticsBuildHit($row, 'public', self::SOURCE_PUBLIC, $this->opts(), 'pep');
        $this->assertSame('download', $r['hit']['hit_type']);
        $this->assertSame('/embc/resources/vrs_steps.docx', $r['hit']['path']);
    }

    public function testBuildHitIgnoresConfiguredUsernames(): void
    {
        $row = analyticsParseLogLine(self::LINE_AUTH, $this->fields());
        $o = $this->opts(['ignore_usernames' => ['idir\\ahaggett']]);
        $r = analyticsBuildHit($row, 'intranet', self::SOURCE_INTRANET, $o, 'pep');
        $this->assertSame('ignored', $r['drop']);
    }

    public function testBuildHitDecodesBeaconLines(): void
    {
        $row = analyticsParseLogLine(self::LINE_BEACON, $this->fields());
        $r = analyticsBuildHit($row, 'intranet', self::SOURCE_INTRANET, $this->opts(), 'pep');
        $this->assertArrayHasKey('hit', $r, json_encode($r));
        $h = $r['hit'];
        $this->assertSame('beacon', $h['via']);
        $this->assertSame('beacon', $h['host'], 'Legacy external hostnames are discarded');
        $this->assertSame('/', $h['path'], 'Beacon access is course-level only');
        $this->assertSame('page', $h['hit_type']);
        $this->assertNull($h['title']);
        $this->assertSame('ITEM-77', $h['site_key']);
        $this->assertNull($h['referrer_host'], 'Full-URL beacon referrer payloads are discarded');
        $this->assertSame(analyticsVisitorKey('pep', 'idir\\jdoe'), $h['visitor_key']);
    }

    public function testBeaconAcceptsOnlyTheExplicitReferringHostname(): void
    {
        foreach (['LearningHub.Example.' => 'learninghub.example', 'xn--bcher-kva.example' => 'xn--bcher-kva.example', 'intranet' => 'intranet'] as $input => $expected) {
            $row = analyticsParseLogLine(self::LINE_BEACON, $this->fields());
            $row['cs-uri-query'] = http_build_query(['s' => 'ITEM-77', 'rh' => $input, 'r' => 'https://private.example/user?secret=never-store']);
            $hit = analyticsBuildHit($row, 'intranet', self::SOURCE_INTRANET, $this->opts(), 'pep')['hit'];
            $this->assertSame($expected, $hit['referrer_host']);
            $this->assertNull($hit['referrer_path']);
            $this->assertNull($hit['title']);
            $this->assertSame('beacon', $hit['host']);
            $this->assertSame('/', $hit['path']);
            $this->assertStringNotContainsString('never-store', json_encode($hit));
        }
    }

    public function testInvalidOrMissingBeaconHostnameNeverFallsBackToAFullUrlOrHeader(): void
    {
        foreach ([null, '', [], ['valid.example'], 'https://valid.example/path?secret=1',
            'valid.example/path', 'valid.example?secret=1', 'valid.example#fragment',
            'user@valid.example', 'valid.example:8443', 'valid.example\\path',
            'bad_label.example', '-bad.example', 'bad-.example', 'bad..example',
            "valid.example\n", "valid.example\0/private", '[2001:db8::1]',
            str_repeat('a', 64) . '.example', str_repeat('abcd.', 51) . 'example'] as $input) {
            $row = analyticsParseLogLine(self::LINE_BEACON, $this->fields());
            $row['cs-uri-query'] = http_build_query(['s' => 'ITEM-77', 'rh' => $input, 'r' => 'https://legacy.example/private']);
            $row['cs(Referer)'] = 'https://course-page.example/private';
            $result = analyticsBuildHit($row, 'intranet', self::SOURCE_INTRANET, $this->opts(), 'pep');
            $this->assertArrayHasKey('hit', $result, 'Invalid metadata must not drop a valid course view');
            $this->assertNull($result['hit']['referrer_host']);
            $this->assertNull($result['hit']['referrer_path']);
        }
    }

    public function testBuildHitBeaconWithoutUsableUrlIsDropped(): void
    {
        $line = str_replace('u=https%3A%2F%2Flearning.gov.bc.ca%2Fpsc%2Fcourse%2Findex.html%3Fx%3D1&', 'u=javascript%3Aalert(1)&', self::LINE_BEACON);
        $row = analyticsParseLogLine($line, $this->fields());
        $r = analyticsBuildHit($row, 'intranet', self::SOURCE_INTRANET, $this->opts(), 'pep');
        $this->assertSame('beacon', $r['drop']);
    }

    // ----- attribution ----------------------------------------------------

    public function testAttributeLongestPrefixWins(): void
    {
        $rules = analyticsCompileRules([
            ['course_id' => 'HUB', 'host' => 'gww.bcpublicservice.gov.bc.ca', 'path_prefix' => '/learning/hiring/'],
            ['course_id' => 'CERT', 'host' => 'gww.bcpublicservice.gov.bc.ca', 'path_prefix' => '/learning/hiring/courses/cert/'],
            ['course_id' => 'PUB1', 'host' => 'learn.bcpublicservice.gov.bc.ca', 'path_prefix' => '/im117/'],
            ['course_id' => 'EXT1', 'host' => '*', 'path_prefix' => 'ITEM-77'],
        ]);
        $g = 'gww.bcpublicservice.gov.bc.ca';
        $this->assertSame('CERT', analyticsAttribute($g, '/learning/hiring/courses/cert/index.html', null, $rules));
        $this->assertSame('CERT', analyticsAttribute($g, '/learning/hiring/courses/cert/', null, $rules));
        $this->assertSame('HUB', analyticsAttribute($g, '/learning/hiring/courses/other/x.html', null, $rules));
        $this->assertNull(analyticsAttribute($g, '/learning/im117/', null, $rules));
        $this->assertNull(analyticsAttribute('learn.bcpublicservice.gov.bc.ca', '/learning/hiring/', null, $rules), 'host-scoped');
        $this->assertSame('PUB1', analyticsAttribute('learn.bcpublicservice.gov.bc.ca', '/im117/story.html', null, $rules));
        $this->assertSame('EXT1', analyticsAttribute('learning.gov.bc.ca', '/anything', 'ITEM-77', $rules), 'site keys match regardless of host');
        $this->assertNull(analyticsAttribute('learning.gov.bc.ca', '/anything', 'OTHER', $rules));
        $this->assertSame('CERT', analyticsAttribute($g, '/learning/hiring/courses/cert/', 'NOPE', $rules), 'path rules still apply when the site key is unknown');
    }

    public function testUrlToHostPrefixCoversUrlsUncAndFilesystemPaths(): void
    {
        $a = $this->aliases();
        $g = 'gww.bcpublicservice.gov.bc.ca';
        $l = 'learn.bcpublicservice.gov.bc.ca';

        $this->assertSame([$g, '/learning/hiring/courses/cert/'], analyticsUrlToHostPrefix('https://gww.bcpublicservice.gov.bc.ca/learning/hiring/courses/cert/index.html', $a));
        $this->assertSame([$g, '/learning/info_mgmt/courses/im117/im_117_html5/'], analyticsUrlToHostPrefix('https://gww.bcpublicservice.gov.bc.ca/learning/info_mgmt/courses/IM117/IM_117_html5/index.html', $a));
        $this->assertSame([$l, '/im117/'], analyticsUrlToHostPrefix('https://learn.bcpublicservice.gov.bc.ca/im117/', $a));
        $this->assertSame([$l, '/im117/'], analyticsUrlToHostPrefix('HTTP://LEARN.bcpublicservice.gov.bc.ca/im117', $a), 'scheme/host case and missing slash');
        $this->assertSame([$l, '/facil_isw/courses/facilitating-results-online/'], analyticsUrlToHostPrefix('https://learn.bcpublicservice.gov.bc.ca/facil_isw/courses/facilitating-results-online/fro-103.html', $a));
        $this->assertSame([$l, '/chg_mgmt/courses/change-management-foundations-fac/'], analyticsUrlToHostPrefix('https://learn.bcpublicservice.gov.bc.ca/chg_mgmt/courses/change-management-foundations-fac/session.php?x=1#top', $a));
        $this->assertSame([$g, '/learning/pcmp/courses/pcmp100/'], analyticsUrlToHostPrefix('\\\\kepler.dmz\\Learning\\pcmp\\courses\\pcmp100', $a));
        $this->assertSame([$g, '/learning/pcmp/courses/pcmp100/'], analyticsUrlToHostPrefix('\\\\KEPLER.dmz\\learning\\pcmp\\courses\\pcmp100\\index.html', $a));
        $this->assertSame([$g, '/learning/hiring/courses/cert/'], analyticsUrlToHostPrefix('E:\\WebSites\\Prod\\BCPSA\\Intranet\\wwwroot\\Learning\\hiring\\courses\\cert', $a));
        $this->assertSame([$l, '/coaching-essentials/'], analyticsUrlToHostPrefix('E:/WebSites/NonSSOLearning/coaching-essentials/home.html', $a));

        $this->assertNull(analyticsUrlToHostPrefix('https://learning.gov.bc.ca/psc/CHIPSPLM/EMPLOYEE/ELM/c/x.GBL?Page=1', $a), 'unknown host');
        $this->assertNull(analyticsUrlToHostPrefix('TESTING', $a));
        $this->assertNull(analyticsUrlToHostPrefix('', $a));
        $this->assertNull(analyticsUrlToHostPrefix('https://learn.bcpublicservice.gov.bc.ca/', $a), 'a bare host root would swallow the whole site');
        $this->assertNull(analyticsUrlToHostPrefix('https://gww.bcpublicservice.gov.bc.ca/learning/', $a), 'the alias base alone is too broad');
        $this->assertNull(analyticsUrlToHostPrefix('\\\\kepler.dmz\\Learning\\', $a));
    }

    public function testDeriveCoursePathRulesFromCourseFields(): void
    {
        $m = $this->mainDb();
        $m->exec("INSERT INTO link_types (id, name) VALUES (1, 'Production Path'), (2, 'ELM Direct Link'), (3, 'Kepler (NIK) Path')");
        // repository_url drives the published prefix: the publisher deploys to
        // /courses/<github-repo-name>/, which is a different namespace from
        // course_name_slug. C4/C5 deliberately differ in the two.
        $m->exec("INSERT INTO courses (course_id, course_name, status, path_live, legacy_content_folder, legacy_content_source, course_name_slug, repository_url, repo_publish_target, repo_published_at) VALUES
            ('C1', 'Cert', 'Active', 'https://gww.bcpublicservice.gov.bc.ca/learning/hiring/courses/cert/index.html', NULL, NULL, NULL, NULL, NULL, NULL),
            ('C2', 'PCMP', 'Active', '\\\\kepler.dmz\\Learning\\pcmp\\courses\\pcmp100', NULL, NULL, NULL, NULL, NULL, NULL),
            ('C3', 'Legacy', 'Active', 'TESTING', 'im/courses/im117', 'learning', NULL, NULL, NULL, NULL),
            ('C4', 'Published', 'Active', NULL, NULL, NULL, 'my-course', 'https://github.com/PSA-Corporate-Learning-Branch/my-course-repo', 'private', '2026-08-01 00:00:00'),
            ('C5', 'PubPublic', 'Active', NULL, NULL, NULL, 'open-course', 'https://github.com/PSA-Corporate-Learning-Branch/open-course-repo', 'public', '2026-08-01 00:00:00'),
            ('C6', 'Unpublished', 'Active', NULL, NULL, NULL, 'draft', 'https://github.com/PSA-Corporate-Learning-Branch/draft-repo', 'private', NULL),
            ('C7', 'ElmOnly', 'Active', 'https://learning.gov.bc.ca/psc/x', NULL, NULL, NULL, NULL, NULL, NULL)");
        $m->exec("INSERT INTO courses_links (course_id, url, link_type_id) VALUES
            ('C1', 'https://learn.bcpublicservice.gov.bc.ca/hiring/courses/cert/', 1),
            ('C1', 'https://learning.gov.bc.ca/psc/CHIPSPLM/x', 2),
            ('C7', 'https://gww.bcpublicservice.gov.bc.ca/learning/elm/courses/elmonly/story.html', 3),
            ('C7', 'https://gww.bcpublicservice.gov.bc.ca/learning/elm/courses/elmonly/mobile/index.html', 3)");

        $rules = analyticsDeriveCoursePathRules($m, $this->aliases(), [
            'private' => 'gww.bcpublicservice.gov.bc.ca',
            'public' => 'learn.bcpublicservice.gov.bc.ca',
        ]);
        $key = fn(array $r) => $r['course_id'] . '|' . $r['host'] . '|' . $r['path_prefix'] . '|' . $r['origin'];
        $got = array_map($key, $rules);
        sort($got);

        $g = 'gww.bcpublicservice.gov.bc.ca';
        $l = 'learn.bcpublicservice.gov.bc.ca';
        $expected = [
            "C1|$g|/learning/hiring/courses/cert/|auto:path_live",
            "C1|$l|/hiring/courses/cert/|auto:links",
            "C2|$g|/learning/pcmp/courses/pcmp100/|auto:path_live",
            "C3|$g|/learning/im/courses/im117/|auto:legacy_folder",
            "C4|$g|/courses/my-course-repo/|auto:published",
            "C5|$l|/courses/open-course-repo/|auto:published",
            "C7|$g|/learning/elm/courses/elmonly/|auto:links",
            "C7|$g|/learning/elm/courses/elmonly/mobile/|auto:links",
        ];
        // Plus: every course answers to its own id as a beacon site key.
        foreach (['C1', 'C2', 'C3', 'C4', 'C5', 'C6', 'C7'] as $cid) {
            $expected[] = "$cid|*|$cid|auto:site_key";
        }
        sort($expected);
        $this->assertSame($expected, $got);
    }

    public function testSyncAutoCoursePathsReplacesAutoRowsAndKeepsManual(): void
    {
        $a = $this->memDb();
        $m = $this->mainDb();
        $m->exec("INSERT INTO link_types (id, name) VALUES (1, 'Production Path')");
        $m->exec("INSERT INTO courses (course_id, course_name, status, path_live) VALUES ('C1', 'Cert', 'Active', 'https://gww.bcpublicservice.gov.bc.ca/learning/hiring/courses/cert/')");
        // The manual rule points at a course that EXISTS: one pointing at a
        // deleted course is now retired, which
        // testManualRulesForADeletedCourseAreRetiredAndTheirHitsFreed covers.
        $a->exec("INSERT INTO course_paths (course_id, host, path_prefix, origin) VALUES ('C1', 'gww.bcpublicservice.gov.bc.ca', '/learning/manual/', 'manual')");
        $a->exec("INSERT INTO course_paths (course_id, host, path_prefix, origin) VALUES ('C8', 'gww.bcpublicservice.gov.bc.ca', '/learning/stale/', 'auto:links')");

        $res = analyticsSyncAutoCoursePaths($a, $m, $this->aliases(), ['private' => 'gww.bcpublicservice.gov.bc.ca', 'public' => 'learn.bcpublicservice.gov.bc.ca']);
        $this->assertSame(2, $res['auto_rules'], 'the path rule and the site-key rule');
        $rows = $a->query("SELECT course_id, path_prefix, origin FROM course_paths ORDER BY course_id, origin")->fetchAll();
        $this->assertSame([
            ['course_id' => 'C1', 'path_prefix' => '/learning/hiring/courses/cert/', 'origin' => 'auto:path_live'],
            ['course_id' => 'C1', 'path_prefix' => 'C1', 'origin' => 'auto:site_key'],
            ['course_id' => 'C1', 'path_prefix' => '/learning/manual/', 'origin' => 'manual'],
        ], $rows);
    }

    public function testPublishedCourseRuleUsesTheRepoSlugThePublisherActuallyDeploysTo(): void
    {
        // auto:published built /courses/<course_name_slug>/, but the publish
        // pipeline deploys to /courses/<github-repo-name>/ (coursePublishSlug()
        // off repository_url, and course.php builds the live link the same
        // way). Two different namespaces — so the rule matched nothing and a
        // published course site recorded no attributed traffic at all.
        $m = $this->mainDb();
        $m->exec("INSERT INTO link_types (id, name) VALUES (1, 'Production Path')");
        $m->exec("INSERT INTO courses (course_id, course_name, status, course_name_slug, repository_url, repo_publish_target, repo_published_at)
            VALUES ('C1', 'Respectful Workplace', 'Active', 'respectful-workplace', 'https://github.com/PSA-Corporate-Learning-Branch/briw-101', 'public', '2026-08-01 10:00:00')");

        $rules = analyticsDeriveCoursePathRules($m, $this->aliases(), ['private' => 'gww.bcpublicservice.gov.bc.ca', 'public' => 'learn.bcpublicservice.gov.bc.ca']);
        $published = array_values(array_filter($rules, fn($r) => $r['origin'] === 'auto:published'));

        $this->assertCount(1, $published);
        $this->assertSame('/courses/briw-101/', $published[0]['path_prefix'], 'the prefix must be the repo slug the publisher deploys to, not the course-name slug');
        $this->assertSame('learn.bcpublicservice.gov.bc.ca', $published[0]['host']);
    }

    public function testManualRulesForADeletedCourseAreRetiredAndTheirHitsFreed(): void
    {
        // A manual rule is validated against the catalog on insert only, and
        // there is no foreign key across database files. Delete the course and
        // the rule lives on: its traffic stays attributed to an id that no
        // longer exists, so it is invisible both on the course page (there
        // isn't one) and on the unattributed worklist.
        $a = $this->memDb();
        $m = $this->mainDb();
        $m->exec("INSERT INTO link_types (id, name) VALUES (1, 'Production Path')");
        $m->exec("INSERT INTO courses (course_id, course_name, status) VALUES ('ALIVE', 'Still here', 'Active')");
        $a->exec("INSERT INTO course_paths (course_id, host, path_prefix, origin) VALUES ('GONE', 'gww.bcpublicservice.gov.bc.ca', '/learning/ghost/', 'manual')");
        $a->prepare("INSERT INTO hits (source, via, ts_utc, date_local, host, path, hit_type, status, course_id) VALUES ('intranet','log','2026-08-01 10:00:00','2026-08-01','gww.bcpublicservice.gov.bc.ca',?,'page',200,'GONE')")
            ->execute(['/learning/ghost/a.html']);

        analyticsSyncAutoCoursePaths($a, $m, $this->aliases(), ['private' => 'gww.bcpublicservice.gov.bc.ca', 'public' => 'learn.bcpublicservice.gov.bc.ca']);

        $this->assertSame(0, (int)$a->query("SELECT COUNT(*) FROM course_paths WHERE course_id = 'GONE'")->fetchColumn(), 'a rule pointing at a course that no longer exists cannot ever be right');
        $this->assertNull($a->query("SELECT course_id FROM hits")->fetchColumn(), 'and its traffic becomes unattributed, so it shows up on the worklist');
    }

    public function testManualRulesForLiveCoursesSurviveTheSync(): void
    {
        $a = $this->memDb();
        $m = $this->mainDb();
        $m->exec("INSERT INTO link_types (id, name) VALUES (1, 'Production Path')");
        $m->exec("INSERT INTO courses (course_id, course_name, status) VALUES ('ALIVE', 'Still here', 'Active')");
        $a->exec("INSERT INTO course_paths (course_id, host, path_prefix, origin) VALUES ('ALIVE', 'gww.bcpublicservice.gov.bc.ca', '/learning/keep/', 'manual')");

        analyticsSyncAutoCoursePaths($a, $m, $this->aliases(), ['private' => 'gww.bcpublicservice.gov.bc.ca', 'public' => 'learn.bcpublicservice.gov.bc.ca']);

        $this->assertSame(1, (int)$a->query("SELECT COUNT(*) FROM course_paths WHERE origin = 'manual'")->fetchColumn());
    }

    public function testABeaconClaimingOneOfOurOwnHostsIsRejected(): void
    {
        // collect.php is public by design, and any authenticated user knows a
        // course id — which every course auto-accepts as its own site key. A
        // forged beacon naming one of our own hosts would both pollute that
        // course's stats and, because the content-inventory feed counts hits by
        // (host, path), suppress the "no traffic in 12 months" warning that
        // guards a deletion. Our own hosts are already covered by the access
        // logs, so a beacon claiming one is either a mistake or an attack;
        // either way it is double counting.
        $line = '2026-08-15 16:39:15 W3SVC4 Kepler 142.34.143.247 GET /lsapp/analytics/collect.php '
            . 'u=https%3A%2F%2Flearn.bcpublicservice.gov.bc.ca%2Fembc%2FResources%2Findex.html&s=C1 443 - 142.34.194.9 HTTP/1.1 '
            . 'Mozilla/5.0+(Windows+NT+10.0;+Win64;+x64)+Chrome/150.0.0.0 - - learn.bcpublicservice.gov.bc.ca 200 0 0 43 538 156';
        $row = analyticsParseLogLine($line, $this->fields());
        $r = analyticsBuildHit($row, 'public', self::SOURCE_PUBLIC, $this->opts(), 'pep');
        $this->assertSame('beacon', $r['drop'] ?? null, 'a beacon naming a host we already read logs for must be dropped');
    }

    public function testABeaconForContentHostedElsewhereIsStillAccepted(): void
    {
        // The whole point of the beacon plane: content we do NOT serve.
        $row = analyticsParseLogLine(self::LINE_BEACON, $this->fields());
        $r = analyticsBuildHit($row, 'intranet', self::SOURCE_INTRANET, $this->opts(), 'pep');
        $this->assertArrayHasKey('hit', $r, json_encode($r));
        $this->assertSame('beacon', $r['hit']['host']);
    }

    public function testSyncAutoCoursePathsIsANoOpWhenNothingChanged(): void
    {
        // The "nothing changed" fast path compared a SQLite ORDER BY (BINARY
        // collation) against a PHP usort (which compares numeric strings
        // NUMERICALLY). Real course ids are 14-digit numeric strings of
        // differing lengths, so the two orders almost never agreed and every
        // ingest tick — every 5 minutes — deleted and reinserted the whole auto
        // rule set, churning created_at and the AUTOINCREMENT counter. The
        // fixture that "proved" the no-op used a single non-numeric id.
        $a = $this->memDb();
        $m = $this->mainDb();
        $m->exec("INSERT INTO link_types (id, name) VALUES (1, 'Production Path')");
        foreach (['20230321115946', '9', '20260409121548', '100'] as $i => $id) {
            $m->exec("INSERT INTO courses (course_id, course_name, status, path_live) VALUES ('$id', 'Course $i', 'Active', 'https://gww.bcpublicservice.gov.bc.ca/learning/c$i/')");
        }
        $hosts = ['private' => 'gww.bcpublicservice.gov.bc.ca', 'public' => 'learn.bcpublicservice.gov.bc.ca'];

        $first = analyticsSyncAutoCoursePaths($a, $m, $this->aliases(), $hosts);
        $this->assertTrue($first['changed'], 'precondition: the first sync writes the rules');
        $ids = $a->query("SELECT MAX(id) FROM course_paths")->fetchColumn();

        $second = analyticsSyncAutoCoursePaths($a, $m, $this->aliases(), $hosts);
        $this->assertFalse($second['changed'], 'an unchanged catalog must not rewrite the rule set');
        $this->assertSame($ids, $a->query("SELECT MAX(id) FROM course_paths")->fetchColumn(), 'no rows were reinserted');
    }

    public function testSyncReattributesWhenOneOfTwoClaimantsStopsClaimingAPrefix(): void
    {
        // $touched was keyed on host|prefix, so a key that survived with a
        // SHRINKING claimant set appeared in neither diff — and the catch-up
        // loop only fired when a course appeared that was not there before.
        // Result: hits stayed attributed to a course that no longer claims the
        // folder, permanently.
        $a = $this->memDb();
        $m = $this->mainDb();
        $m->exec("INSERT INTO link_types (id, name) VALUES (1, 'Production Path')");
        $m->exec("INSERT INTO courses (course_id, course_name, status, path_live) VALUES ('AAA', 'Keeper', 'Active', 'https://gww.bcpublicservice.gov.bc.ca/learning/shared/')");
        $m->exec("INSERT INTO courses (course_id, course_name, status, path_live) VALUES ('BBB', 'Leaver', 'Active', 'https://gww.bcpublicservice.gov.bc.ca/learning/shared/')");
        $hosts = ['private' => 'gww.bcpublicservice.gov.bc.ca', 'public' => 'learn.bcpublicservice.gov.bc.ca'];
        $a->prepare("INSERT INTO hits (source, via, ts_utc, date_local, host, path, hit_type, status) VALUES ('intranet','log','2026-08-01 10:00:00','2026-08-01','gww.bcpublicservice.gov.bc.ca',?,'page',200)")
            ->execute(['/learning/shared/a.html']);

        analyticsSyncAutoCoursePaths($a, $m, $this->aliases(), $hosts);
        $owner = $a->query("SELECT course_id FROM hits")->fetchColumn();
        $this->assertContains($owner, ['AAA', 'BBB'], 'precondition: attributed to one of the claimants');

        // The loser of the tie stops claiming the folder.
        $m->exec("UPDATE courses SET path_live = 'https://gww.bcpublicservice.gov.bc.ca/learning/elsewhere/' WHERE course_id = '" . $owner . "'");
        analyticsSyncAutoCoursePaths($a, $m, $this->aliases(), $hosts);

        $this->assertNotSame($owner, $a->query("SELECT course_id FROM hits")->fetchColumn(), 'the hit must move off the course that stopped claiming the prefix');
    }

    public function testSyncAutoCoursePathsReattributesExistingHitsUnderChangedPrefixes(): void
    {
        $a = $this->memDb();
        $ins = $a->prepare("INSERT INTO hits (source, via, ts_utc, date_local, host, path, hit_type, status) VALUES ('intranet','log','2026-08-01 10:00:00','2026-08-01','gww.bcpublicservice.gov.bc.ca',?,'page',200)");
        $ins->execute(['/learning/briw/index.html']);
        $ins->execute(['/learning/briw/module2.html']);
        $ins->execute(['/learning/other/']);

        $m = $this->mainDb();
        $m->exec("INSERT INTO courses (course_id, course_name, status, legacy_content_folder, legacy_content_source) VALUES ('BRIW', 'Briw', 'Active', 'BRIW', 'learning')");
        $res = analyticsSyncAutoCoursePaths($a, $m, $this->aliases(), []);
        $this->assertTrue($res['changed']);
        $this->assertSame(2, $res['reattributed'], 'the folder claims its existing hits');
        $this->assertSame(2, (int)$a->query("SELECT COUNT(*) FROM hits WHERE course_id = 'BRIW'")->fetchColumn());

        // Untie it: the hits fall back to unattributed.
        $m->exec("UPDATE courses SET legacy_content_folder = NULL");
        $res = analyticsSyncAutoCoursePaths($a, $m, $this->aliases(), []);
        $this->assertSame(2, $res['reattributed']);
        $this->assertSame(0, (int)$a->query("SELECT COUNT(*) FROM hits WHERE course_id IS NOT NULL")->fetchColumn());

        // No change: no work.
        $res = analyticsSyncAutoCoursePaths($a, $m, $this->aliases(), []);
        $this->assertFalse($res['changed']);
    }

    // ----- ingest ---------------------------------------------------------

    public function testIngestRunOnceStoresHitsCursorsCountersAndVisitors(): void
    {
        $dir = $this->tempDir();
        // An older, finished file and today's file (newest by name).
        $this->writeLog($dir, 'u_ex260814.log', [self::LINE_PAGE, self::LINE_CSS, self::LINE_404]);
        touch($dir . '/u_ex260814.log', time() - 3600);
        $this->writeLog($dir, 'u_ex260815.log', [self::LINE_GOOGLEBOT, self::LINE_DOCX, self::LINE_EXCHANGE, self::LINE_JSON_NOUA, self::LINE_PAGE]);

        $a = $this->memDb();
        $a->exec("INSERT INTO course_paths (course_id, host, path_prefix, origin) VALUES ('COACH', 'learn.bcpublicservice.gov.bc.ca', '/coaching-essentials/', 'manual')");

        $sources = ['public' => self::SOURCE_PUBLIC + ['log_dir' => $dir]];
        $sources['public']['log_dir'] = $dir;
        $res = analyticsIngestRunOnce($a, null, [
            'sources' => $sources,
            'pepper' => 'pep',
            'options' => $this->opts(),
            'max_seconds' => 30,
        ]);

        $this->assertSame(1, count($res['sources']));
        $s = $res['sources']['public'];
        $this->assertSame(8, $s['lines_read']);
        $this->assertSame(3, $s['hits_stored'], json_encode($s));
        $this->assertSame(1, $s['dropped_status']);
        $this->assertSame(1, $s['dropped_asset'], 'css');
        $this->assertGreaterThanOrEqual(1, $s['dropped_bot']);
        $this->assertSame(1, $s['dropped_ignored'], '/lsapp/ ical');
        $this->assertSame(2, $s['files_touched']);
        $this->assertFalse($res['budget_exhausted']);

        $hits = $a->query("SELECT * FROM hits ORDER BY id")->fetchAll();
        $this->assertCount(3, $hits);
        $this->assertSame('/coaching-essentials/home.html', $hits[0]['path']);
        $this->assertSame('COACH', $hits[0]['course_id']);
        $this->assertSame('download', $hits[1]['hit_type']);
        $this->assertNull($hits[1]['course_id']);
        $this->assertSame('COACH', $hits[2]['course_id']);

        $files = $a->query("SELECT filename, byte_offset, completed_at FROM log_files ORDER BY filename")->fetchAll();
        $this->assertCount(2, $files);
        $this->assertNotNull($files[0]['completed_at'], 'older file is done');
        $this->assertNull($files[1]['completed_at'], 'newest file stays open');
        $this->assertSame(filesize($dir . '/u_ex260815.log'), (int)$files[1]['byte_offset']);

        $this->assertSame(0, (int)$a->query("SELECT COUNT(*) FROM visitors")->fetchColumn(), 'anonymous public traffic creates no visitors');
        $run = $a->query("SELECT * FROM ingest_runs")->fetch();
        $this->assertNotNull($run);
        $this->assertSame(3, (int)$run['hits_stored']);
    }

    public function testIngestResumesFromCursorAndHoldsBackPartialLastLine(): void
    {
        $dir = $this->tempDir();
        $log = $this->writeLog($dir, 'u_ex260815.log', [self::LINE_PAGE]);
        $a = $this->memDb();
        $cfg = ['sources' => ['public' => array_replace(self::SOURCE_PUBLIC, ['log_dir' => $dir])], 'pepper' => 'pep', 'options' => $this->opts(), 'max_seconds' => 30];

        $r1 = analyticsIngestRunOnce($a, null, $cfg);
        $this->assertSame(1, $r1['sources']['public']['hits_stored']);
        $offset1 = (int)$a->query("SELECT byte_offset FROM log_files")->fetchColumn();
        $this->assertSame(filesize($log), $offset1);

        // IIS is mid-write: a complete line plus a partial one without newline.
        file_put_contents($log, self::LINE_DOCX . "\n" . substr(self::LINE_PAGE, 0, 80), FILE_APPEND);
        $r2 = analyticsIngestRunOnce($a, null, $cfg);
        $this->assertSame(1, $r2['sources']['public']['hits_stored'], 'only the complete appended line');
        $this->assertSame(2, (int)$a->query("SELECT COUNT(*) FROM hits")->fetchColumn());
        $offset2 = (int)$a->query("SELECT byte_offset FROM log_files")->fetchColumn();
        $this->assertSame($offset1 + strlen(self::LINE_DOCX) + 1, $offset2, 'cursor stops at the start of the partial line');

        // The rest of the line arrives.
        file_put_contents($log, substr(self::LINE_PAGE, 80) . "\n", FILE_APPEND);
        $r3 = analyticsIngestRunOnce($a, null, $cfg);
        $this->assertSame(1, $r3['sources']['public']['hits_stored']);
        $this->assertSame(3, (int)$a->query("SELECT COUNT(*) FROM hits")->fetchColumn());

        // Nothing new: a cheap no-op.
        $r4 = analyticsIngestRunOnce($a, null, $cfg);
        $this->assertSame(0, $r4['sources']['public']['hits_stored']);
        $this->assertSame(0, $r4['sources']['public']['lines_read']);
    }

    public function testIngestSurvivesFieldsDirectiveChangeMidFileAndOnResume(): void
    {
        $dir = $this->tempDir();
        $log = $dir . '/u_ex260815.log';
        $short = '#Fields: date time cs-method cs-uri-stem cs-uri-query cs-username sc-status cs(User-Agent)';
        file_put_contents($log, "#Software: x\n" . self::FIELDS_LINE . "\n" . self::LINE_PAGE . "\n"
            . "#Software: x\n#Version: 1.0\n" . $short . "\n"
            . "2026-08-15 18:00:00 GET /coaching-essentials/module2.html - - 200 Mozilla/5.0+(Windows)\n");
        $a = $this->memDb();
        $cfg = ['sources' => ['public' => array_replace(self::SOURCE_PUBLIC, ['log_dir' => $dir])], 'pepper' => 'pep', 'options' => $this->opts(), 'max_seconds' => 30];
        analyticsIngestRunOnce($a, null, $cfg);
        $this->assertSame(2, (int)$a->query("SELECT COUNT(*) FROM hits")->fetchColumn());

        // Resume: the stored fields_json must let the short layout keep parsing.
        file_put_contents($log, "2026-08-15 18:05:00 GET /coaching-essentials/module3.html - - 200 Mozilla/5.0+(Windows)\n", FILE_APPEND);
        analyticsIngestRunOnce($a, null, $cfg);
        $paths = $a->query("SELECT path FROM hits ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame(['/coaching-essentials/home.html', '/coaching-essentials/module2.html', '/coaching-essentials/module3.html'], $paths);
    }

    public function testBeaconHitAttributesThroughTheAutoSiteKeyRuleAndCollectorEmitsAGif(): void
    {
        $dir = $this->tempDir();
        $this->writeLog($dir, 'u_ex260815.log', [self::LINE_BEACON]);
        $a = $this->memDb();
        $m = $this->mainDb();
        $m->exec("INSERT INTO courses (course_id, course_name, status) VALUES ('ITEM-77', 'External course', 'Active')");
        $cfg = ['sources' => ['intranet' => array_replace(self::SOURCE_INTRANET, ['log_dir' => $dir])], 'pepper' => 'pep', 'options' => $this->opts(), 'max_seconds' => 30];
        analyticsIngestRunOnce($a, $m, $cfg);
        $hit = $a->query("SELECT via, host, path, site_key, course_id FROM hits")->fetch();
        $this->assertSame(['via' => 'beacon', 'host' => 'beacon', 'path' => '/', 'site_key' => 'ITEM-77', 'course_id' => 'ITEM-77'], $hit);
        $sites = analyticsBeaconSites($a, '2026-08-01', '2026-08-31');
        $this->assertSame('ITEM-77', $sites[0]['site_key']);
        $this->assertSame(1, $sites[0]['hits']);
        $hosts = analyticsBeaconHosts($a, '2026-08-01', '2026-08-31');
        $this->assertSame('beacon', $hosts[0]['host']);

        // The collector itself: a 42-byte GIF and nothing else, no app code loaded.
        ob_start();
        include __DIR__ . '/../../analytics/collect.php';
        $gif = ob_get_clean();
        $this->assertSame(42, strlen($gif));
        $this->assertSame('GIF89a', substr($gif, 0, 6));
        $src = file_get_contents(__DIR__ . '/../../analytics/collect.php');
        $this->assertStringNotContainsString('require', $src, 'collect.php loads no application code');
        $this->assertStringNotContainsString('PDO', $src);

        // Snippet generator.
        $snippet = analyticsBeaconSnippet('ITEM-77', 'https://public.example/analytics');
        $this->assertNotNull($snippet);
        $this->assertStringContainsString('data-site="ITEM-77"', $snippet['script']);
        $this->assertStringContainsString('/analytics/a.js"', $snippet['script']);
        $this->assertStringContainsString('collect.php?s=ITEM-77', $snippet['noscript']);
    }

    public function testBeaconUsesOnlyTheConfiguredPublicDirectory(): void
    {
        $snippet = analyticsBeaconSnippet('ITEM-77', 'https://public.example/tracking/courses/');
        $this->assertNotNull($snippet);
        $this->assertSame('https://public.example/tracking/courses/a.js', $snippet['script_url']);
        $this->assertSame('https://public.example/tracking/courses/collect.php', $snippet['collect_url']);
        $this->assertStringContainsString('referrerpolicy="no-referrer"', $snippet['script']);
        $this->assertStringContainsString('referrerpolicy="no-referrer"', $snippet['noscript']);
        $this->assertStringNotContainsString('data-fallback', $snippet['script']);
        $this->assertNotNull(analyticsBeaconUrls('http://127.0.0.1:8385/analytics'));
    }

    public function testBeaconDoesNotFallBackToThePrivateAppForMissingOrInvalidPublicUrls(): void
    {
        foreach ([
            '', '/analytics', '//public.example/analytics', 'not a URL',
            'http://public.example/analytics', 'ftp://public.example/analytics',
            'https://IDIR:secret@public.example/analytics',
            'https://public.example/analytics?token=secret',
            'https://public.example/analytics#fragment',
        ] as $url) {
            $this->assertNull(analyticsBeaconSnippet('ITEM-77', $url), $url);
        }
    }

    public function testBasicAuthenticatedLogAndAnonymousBeaconHaveDifferentIdentityCoverage(): void
    {
        $privateRow = analyticsParseLogLine(self::LINE_AUTH, $this->fields());
        $this->assertNotNull($privateRow);
        $private = analyticsBuildHit($privateRow, 'intranet', self::SOURCE_INTRANET, $this->opts(), 'pep');
        $this->assertSame(analyticsVisitorKey('pep', 'idir\\ahaggett'), $private['hit']['visitor_key']);
        $this->assertTrue($private['hit']['authenticated']);

        $publicRow = array_replace($privateRow, [
            'cs-uri-stem' => '/lsapp/analytics/collect.php',
            'cs-uri-query' => 's=ITEM-77&rh=learning.gov.bc.ca',
            'cs-host' => 'learn.bcpublicservice.gov.bc.ca',
            'cs-username' => null,
        ]);
        $public = analyticsBuildHit($publicRow, 'public', self::SOURCE_PUBLIC, $this->opts(), 'pep');
        $this->assertSame('beacon', $public['hit']['via']);
        $this->assertSame('ITEM-77', $public['hit']['site_key']);
        $this->assertSame('learning.gov.bc.ca', $public['hit']['referrer_host']);
        $this->assertNull($public['hit']['visitor_key']);
        $this->assertNull($public['hit']['username']);
        $this->assertFalse($public['hit']['authenticated']);

        // A Basic Auth challenge is not a successful content view.
        $challenge = array_replace($privateRow, ['sc-status' => '401']);
        $this->assertSame(['drop' => 'status', 'status' => 401], analyticsBuildHit($challenge, 'intranet', self::SOURCE_INTRANET, $this->opts(), 'pep'));
    }

    public function testIngestUpsertsVisitorsWithPendingIdirOnlyForAuthenticatedSources(): void
    {
        $dir = $this->tempDir();
        $this->writeLog($dir, 'u_ex260815.log', [self::LINE_AUTH, self::LINE_AUTH, self::LINE_BEACON]);
        $a = $this->memDb();
        analyticsAddCoursePath($a, 'ITEM-77', '*', 'ITEM-77', null);
        $cfg = ['sources' => ['intranet' => array_replace(self::SOURCE_INTRANET, ['log_dir' => $dir])], 'pepper' => 'pep', 'options' => $this->opts(), 'max_seconds' => 30];
        analyticsIngestRunOnce($a, null, $cfg);

        $this->assertSame(3, (int)$a->query("SELECT COUNT(*) FROM hits")->fetchColumn());
        $visitors = $a->query("SELECT visitor_key, idir_pending, first_seen, last_seen FROM visitors ORDER BY idir_pending")->fetchAll();
        $this->assertCount(2, $visitors);
        $this->assertSame('ahaggett', $visitors[0]['idir_pending']);
        $this->assertSame(analyticsVisitorKey('pep', 'idir\\ahaggett'), $visitors[0]['visitor_key']);
        $this->assertSame('jdoe', $visitors[1]['idir_pending']);
        $this->assertSame('2026-08-16 03:10:00', $visitors[0]['first_seen']);
        // The resolver's TTL counts from when we started holding the IDIR (ingest time),
        // not from the hit's own timestamp — a backfill must not expire IDIRs unseen.
        $since = $a->query("SELECT idir_pending_since FROM visitors WHERE idir_pending = 'ahaggett'")->fetchColumn();
        $this->assertNotSame('2026-08-16 03:10:00', $since);
        $this->assertGreaterThanOrEqual(gmdate('Y-m-d H:i:s', time() - 60), $since);

        // The hits table never carries the plaintext.
        $cols = array_column($a->query("PRAGMA table_info(hits)")->fetchAll(), 'name');
        $this->assertNotContains('username', $cols);
        $this->assertNotContains('idir', $cols);
        $this->assertNotContains('idir_pending', $cols);

        // A resolved visitor's dimensions are copied onto new hits at insert.
        $a->exec("UPDATE visitors SET ministry = 'Ministry of Testing', division = 'Div', branch = 'Br', resolved_at = datetime('now'), idir_pending = NULL WHERE idir_pending = 'ahaggett'");
        file_put_contents($dir . '/u_ex260815.log', self::LINE_AUTH . "\n", FILE_APPEND);
        analyticsIngestRunOnce($a, null, $cfg);
        $last = $a->query("SELECT ministry, division FROM hits ORDER BY id DESC LIMIT 1")->fetch();
        $this->assertSame('Ministry of Testing', $last['ministry']);
        $this->assertSame('Div', $last['division']);
        // ...and resolution is not undone by the re-sighting.
        $this->assertNull($a->query("SELECT idir_pending FROM visitors WHERE ministry = 'Ministry of Testing'")->fetchColumn());
    }

    public function testIngestSameSourceIsIdempotentAcrossRunsAndSkipsUnreadableDir(): void
    {
        $dir = $this->tempDir();
        $this->writeLog($dir, 'u_ex260815.log', [self::LINE_PAGE, self::LINE_DOCX]);
        $a = $this->memDb();
        $cfg = ['sources' => [
            'public' => array_replace(self::SOURCE_PUBLIC, ['log_dir' => $dir]),
            'intranet' => array_replace(self::SOURCE_INTRANET, ['log_dir' => $dir . '/does-not-exist']),
            'off' => array_replace(self::SOURCE_INTRANET, ['log_dir' => '']),
        ], 'pepper' => 'pep', 'options' => $this->opts(), 'max_seconds' => 30];
        analyticsIngestRunOnce($a, null, $cfg);
        $res = analyticsIngestRunOnce($a, null, $cfg);
        $this->assertSame(2, (int)$a->query("SELECT COUNT(*) FROM hits")->fetchColumn());
        $this->assertNotNull($res['sources']['intranet']['error']);
        $this->assertArrayNotHasKey('off', $res['sources'], 'sources without a log_dir are disabled, not errors');
    }

    public function testIngestBudgetStopsBetweenBatchesAndResumesCleanly(): void
    {
        $dir = $this->tempDir();
        $lines = array_fill(0, 1200, self::LINE_PAGE);
        $this->writeLog($dir, 'u_ex260815.log', $lines);
        $a = $this->memDb();
        $cfg = ['sources' => ['public' => array_replace(self::SOURCE_PUBLIC, ['log_dir' => $dir])], 'pepper' => 'pep', 'options' => $this->opts(), 'max_seconds' => 0, 'batch_size' => 500];
        $r1 = analyticsIngestRunOnce($a, null, $cfg);
        $this->assertTrue($r1['budget_exhausted']);
        $n1 = (int)$a->query("SELECT COUNT(*) FROM hits")->fetchColumn();
        $this->assertSame(500, $n1, 'one batch per zero-second budget');

        $cfg['max_seconds'] = 30;
        $r2 = analyticsIngestRunOnce($a, null, $cfg);
        $this->assertFalse($r2['budget_exhausted']);
        $this->assertSame(1200, (int)$a->query("SELECT COUNT(*) FROM hits")->fetchColumn(), 'no duplicates, no gaps');
    }

    public function testIngestSkipsFilesOlderThanRetentionWithoutReadingThem(): void
    {
        $dir = $this->tempDir();
        $this->writeLog($dir, 'u_ex210514.log', [self::LINE_PAGE, self::LINE_PAGE]);
        touch($dir . '/u_ex210514.log', strtotime('2021-05-14 17:00:00'));
        $this->writeLog($dir, 'u_extend1.log', [self::LINE_PAGE]);
        $a = $this->memDb();
        $cfg = ['sources' => ['public' => array_replace(self::SOURCE_PUBLIC, ['log_dir' => $dir])], 'pepper' => 'pep', 'options' => $this->opts(), 'max_seconds' => 30];
        $res = analyticsIngestRunOnce($a, null, $cfg);
        $this->assertSame(1, $res['sources']['public']['hits_stored'], 'only the live file');
        $this->assertSame(1, $res['sources']['public']['files_skipped_old']);
        $this->assertSame(1, $res['sources']['public']['files_touched']);
        $old = $a->query("SELECT byte_offset, completed_at FROM log_files WHERE filename = 'u_ex210514.log'")->fetch();
        $this->assertNotNull($old['completed_at'], 'recorded as done so it is never re-examined');
        $this->assertSame(0, (int)$old['byte_offset']);

        // An explicit ignore_before can pull old files back in — on a FRESH
        // database. See testWideningIgnoreBeforeReopensFilesSkippedAsTooOld for
        // the case that actually matters: the same database, already carrying
        // the skip.
        $b = $this->memDb();
        $res2 = analyticsIngestRunOnce($b, null, $cfg + ['ignore_before' => '2020-01-01']);
        $this->assertSame(3, $res2['sources']['public']['hits_stored']);
    }

    public function testWideningIgnoreBeforeReopensFilesSkippedAsTooOld(): void
    {
        // The CLI help offers --ignore-before as a way to widen the window, but
        // a file auto-skipped as too old was recorded completed_at, and the
        // completed short-circuit ran before the retention branch — which was
        // itself gated on there being no cursor at all. So the flag could only
        // ever narrow. A file skipped without being read must be reconsidered
        // once the window would include it.
        $dir = $this->tempDir();
        $this->writeLog($dir, 'u_ex210514.log', [self::LINE_PAGE, self::LINE_PAGE]);
        touch($dir . '/u_ex210514.log', strtotime('2021-05-14 17:00:00'));
        $a = $this->memDb();
        $cfg = ['sources' => ['public' => array_replace(self::SOURCE_PUBLIC, ['log_dir' => $dir])], 'pepper' => 'pep', 'options' => $this->opts(), 'max_seconds' => 30];

        $first = analyticsIngestRunOnce($a, null, $cfg);
        $this->assertSame(0, $first['sources']['public']['hits_stored'], 'precondition: skipped as too old');
        $this->assertSame(1, $first['sources']['public']['files_skipped_old']);

        // Same database, widened window.
        $second = analyticsIngestRunOnce($a, null, $cfg + ['ignore_before' => '2020-01-01']);
        $this->assertSame(2, $second['sources']['public']['hits_stored'], 'the skipped file must be read once the window includes it');

        // And it stays read — not re-read on the next pass.
        $third = analyticsIngestRunOnce($a, null, $cfg + ['ignore_before' => '2020-01-01']);
        $this->assertSame(0, $third['sources']['public']['hits_stored'], 'no duplicates on a repeat pass');
        $this->assertSame(2, (int)$a->query("SELECT COUNT(*) FROM hits")->fetchColumn());
    }

    public function testRepointingASourcesLogDirDoesNotSilentlySkipTheNewFiles(): void
    {
        // log_files was keyed on (source, filename) with no directory, so
        // same-named files in a new folder looked already-complete. Daily files
        // would ingest normally while the historical window was silently
        // skipped — the source appears to be working.
        $old = $this->tempDir();
        $this->writeLog($old, 'u_ex260815.log', [self::LINE_PAGE]);
        $a = $this->memDb();
        $cfgOld = ['sources' => ['public' => array_replace(self::SOURCE_PUBLIC, ['log_dir' => $old])], 'pepper' => 'pep', 'options' => $this->opts(), 'max_seconds' => 30];
        $this->assertSame(1, analyticsIngestRunOnce($a, null, $cfgOld)['sources']['public']['hits_stored']);

        // Operator repoints the source at the real log share, which happens to
        // use the same daily filenames.
        $new = $this->tempDir();
        $this->writeLog($new, 'u_ex260815.log', [self::LINE_PAGE, self::LINE_DOCX]);
        $cfgNew = ['sources' => ['public' => array_replace(self::SOURCE_PUBLIC, ['log_dir' => $new])], 'pepper' => 'pep', 'options' => $this->opts(), 'max_seconds' => 30];

        $res = analyticsIngestRunOnce($a, null, $cfgNew);
        $this->assertSame(2, $res['sources']['public']['hits_stored'], 'a different directory is a different file: read it');
        $this->assertSame(3, (int)$a->query("SELECT COUNT(*) FROM hits")->fetchColumn());

        // Repointing back does not re-read what that directory already yielded.
        $this->assertSame(0, analyticsIngestRunOnce($a, null, $cfgOld)['sources']['public']['hits_stored']);
    }

    public function testMigratingLogFilesKeepsExistingCursorsSoNothingIsReingested(): void
    {
        // The re-key must not orphan existing cursors. If it did, every log
        // would be read again from offset 0 — and `hits` has no unique
        // constraint, so the duplicates would be silent and permanent.
        $dir = $this->tempDir();
        $this->writeLog($dir, 'u_ex260815.log', [self::LINE_PAGE, self::LINE_DOCX]);
        $a = $this->memDb();

        // Rebuild the OLD shape, keyed (source, filename) with no directory,
        // holding a cursor that says this file is fully read.
        $size = filesize($dir . '/u_ex260815.log');
        $a->exec("DROP TABLE log_files");
        $a->exec("CREATE TABLE log_files (source TEXT NOT NULL, filename TEXT NOT NULL, byte_offset INTEGER NOT NULL DEFAULT 0,
            size_seen INTEGER NOT NULL DEFAULT 0, fields_json TEXT, last_ts TEXT, completed_at TEXT, updated_at TEXT,
            PRIMARY KEY (source, filename))");
        $a->exec("INSERT INTO log_files (source, filename, byte_offset, size_seen, updated_at) VALUES ('public', 'u_ex260815.log', $size, $size, '2026-08-15 12:00:00')");

        $cfg = ['sources' => ['public' => array_replace(self::SOURCE_PUBLIC, ['log_dir' => $dir])], 'pepper' => 'pep', 'options' => $this->opts(), 'max_seconds' => 30];
        analyticsMigrateLogFilesKey($a, ['public' => $dir]);

        $row = $a->query("SELECT log_dir, byte_offset FROM log_files WHERE filename = 'u_ex260815.log'")->fetch();
        $this->assertSame($dir, $row['log_dir'], 'a legacy cursor belongs to the directory its source is configured to read');
        $this->assertSame($size, (int)$row['byte_offset'], 'and keeps its offset');

        $res = analyticsIngestRunOnce($a, null, $cfg);
        $this->assertSame(0, $res['sources']['public']['hits_stored'], 'nothing may be re-ingested');
        $this->assertSame(0, (int)$a->query("SELECT COUNT(*) FROM hits")->fetchColumn());
    }

    public function testTheNoScriptBeaconPixelIsRecordedViaTheReferer(): void
    {
        // The generated <noscript> pixel sends only ?s=<key> — it has no way to
        // know its own page URL without JS. The beacon branch returned
        // ['drop' => 'beacon'] on a missing u= before ever consulting
        // cs(Referer), so the documented no-JS fallback recorded nothing at
        // all, while a.js, the guide and the snippet in two UIs all promised
        // otherwise.
        $line = '2026-08-15 16:39:15 W3SVC4 Kepler 142.34.143.247 GET /lsapp/analytics/collect.php s=COURSE1 443 - 142.34.194.9 HTTP/1.1 '
            . 'Mozilla/5.0+(Windows+NT+10.0;+Win64;+x64)+AppleWebKit/537.36+(KHTML,+like+Gecko)+Chrome/150.0.0.0+Safari/537.36 - '
            . 'https://learning.gov.bc.ca/embc/Resources/index.html learn.bcpublicservice.gov.bc.ca 200 0 0 43 538 156';
        $row = analyticsParseLogLine($line, analyticsParseFieldsDirective(self::FIELDS_LINE));
        $this->assertNotNull($row);

        $r = analyticsBuildHit($row, 'public', self::SOURCE_PUBLIC, $this->opts(), 'pep');

        $this->assertArrayHasKey('hit', $r, 'the no-JS pixel must be recorded, not dropped: ' . json_encode($r));
        $hit = $r['hit'];
        $this->assertSame('beacon', $hit['via']);
        $this->assertSame('beacon', $hit['host']);
        $this->assertSame('/', $hit['path'], 'The Referer is deliberately discarded');
        $this->assertSame('COURSE1', $hit['site_key']);
    }

    public function testACourseBeaconNeedsNeitherUrlNorReferer(): void
    {
        $line = '2026-08-15 16:39:15 W3SVC4 Kepler 142.34.143.247 GET /lsapp/analytics/collect.php s=COURSE1 443 - 142.34.194.9 HTTP/1.1 '
            . 'Mozilla/5.0+(Windows+NT+10.0;+Win64;+x64)+Chrome/150.0.0.0 - - learn.bcpublicservice.gov.bc.ca 200 0 0 43 538 156';
        $row = analyticsParseLogLine($line, analyticsParseFieldsDirective(self::FIELDS_LINE));
        $r = analyticsBuildHit($row, 'public', self::SOURCE_PUBLIC, $this->opts(), 'pep');
        $this->assertSame('COURSE1', $r['hit']['site_key'] ?? null, 'The registered course label is enough');
    }

    public function testASourceThatStopsOnTheBatchBoundaryDoesNotStayBehindForever(): void
    {
        // Reproduces the reported case end to end: a file whose line count is
        // an exact multiple of the batch size makes the runner stop having read
        // everything, and it records budget_exhausted = 1. The next pass has
        // nothing to read and writes no run row, so the exhausted row stayed
        // the most recent one — blocking rollups, de-identification and the
        // content feed for a source that was actually caught up.
        $dir = $this->tempDir();
        $this->writeLog($dir, 'u_ex260815.log', array_fill(0, 4, self::LINE_PAGE));
        $a = $this->memDb();
        $cfg = [
            'sources' => ['public' => array_replace(self::SOURCE_PUBLIC, ['log_dir' => $dir])],
            'pepper' => 'pep', 'options' => $this->opts(), 'max_seconds' => 30,
            'batch_size' => 50,
        ];

        analyticsIngestRunOnce($a, null, $cfg);
        // Force the reported state: the last run says exhausted even though the
        // file was fully read.
        $a->exec("UPDATE ingest_runs SET budget_exhausted = 1 WHERE id = (SELECT MAX(id) FROM ingest_runs)");
        $this->assertSame(['public'], analyticsSourcesBehind($a, ['public']), 'precondition: stuck behind');

        // A second, clean pass: nothing new to read.
        $second = analyticsIngestRunOnce($a, null, $cfg);
        $this->assertSame(0, $second['sources']['public']['lines_read']);

        $this->assertSame([], analyticsSourcesBehind($a, ['public']), 'the clean pass must clear the stuck flag');
    }

    // ----- manual rules + reattribution -----------------------------------

    public function testManualRuleAddAndDeleteReattributeExistingHits(): void
    {
        $dir = $this->tempDir();
        $this->writeLog($dir, 'u_ex260815.log', [self::LINE_PAGE, self::LINE_DOCX]);
        $a = $this->memDb();
        $cfg = ['sources' => ['public' => array_replace(self::SOURCE_PUBLIC, ['log_dir' => $dir])], 'pepper' => 'pep', 'options' => $this->opts(), 'max_seconds' => 30];
        analyticsIngestRunOnce($a, null, $cfg);
        $this->assertSame(0, (int)$a->query("SELECT COUNT(*) FROM hits WHERE course_id IS NOT NULL")->fetchColumn());

        $res = analyticsAddCoursePath($a, 'COACH', 'learn.bcpublicservice.gov.bc.ca', 'Coaching-Essentials', 7);
        $this->assertSame('success', $res['type'], $res['message']);
        $rule = $a->query("SELECT * FROM course_paths")->fetch();
        $this->assertSame('/coaching-essentials/', $rule['path_prefix'], 'normalized: lowercase, leading and trailing slash');
        $this->assertSame('manual', $rule['origin']);
        $this->assertSame(7, (int)$rule['created_by_id']);
        $this->assertSame(1, (int)$a->query("SELECT COUNT(*) FROM hits WHERE course_id = 'COACH'")->fetchColumn());

        $dup = analyticsAddCoursePath($a, 'COACH', 'learn.bcpublicservice.gov.bc.ca', '/coaching-essentials/', 7);
        $this->assertSame('warning', $dup['type']);

        $bad = analyticsAddCoursePath($a, 'COACH', 'learn.bcpublicservice.gov.bc.ca', '/', 7);
        $this->assertSame('danger', $bad['type'], 'a bare / would swallow the whole host');

        $del = analyticsDeleteCoursePath($a, (int)$rule['id']);
        $this->assertSame('success', $del['type']);
        $this->assertSame(0, (int)$a->query("SELECT COUNT(*) FROM hits WHERE course_id IS NOT NULL")->fetchColumn());
    }

    // ----- query helpers ----------------------------------------------------

    public function testCourseSummaryDailyAndTopPages(): void
    {
        $a = $this->memDb();
        $ins = $a->prepare("INSERT INTO hits (source, via, ts_utc, date_local, host, path, hit_type, status, course_id, visitor_key) VALUES ('public','log',?,?,'h',?,?,200,'C1',?)");
        $ins->execute(['2026-08-01 10:00:00', '2026-08-01', '/c1/a.html', 'page', 'v1']);
        $ins->execute(['2026-08-01 11:00:00', '2026-08-01', '/c1/a.html', 'page', 'v2']);
        $ins->execute(['2026-08-02 10:00:00', '2026-08-02', '/c1/b.html', 'page', 'v1']);
        $ins->execute(['2026-08-02 10:00:00', '2026-08-02', '/c1/g.pdf', 'download', null]);
        $ins->execute(['2026-07-01 10:00:00', '2026-07-01', '/c1/a.html', 'page', 'v3']);

        $sum = analyticsCourseSummary($a, 'C1', '2026-08-01', '2026-08-31');
        $this->assertSame(3, $sum['page_hits']);
        $this->assertSame(1, $sum['download_hits']);
        $this->assertSame(2, $sum['visitors']);
        $this->assertSame(1, $sum['anonymous_hits']);
        $this->assertSame(2, $sum['active_days']);

        $daily = analyticsCourseDaily($a, 'C1', '2026-08-01', '2026-08-03');
        $this->assertSame(['2026-08-01', '2026-08-02', '2026-08-03'], array_keys($daily));
        $this->assertSame(['hits' => 2, 'visitors' => 2], $daily['2026-08-01']);
        $this->assertSame(['hits' => 2, 'visitors' => 1], $daily['2026-08-02']);
        $this->assertSame(['hits' => 0, 'visitors' => 0], $daily['2026-08-03']);

        $top = analyticsCourseTopPages($a, 'C1', '2026-08-01', '2026-08-31', 10);
        $this->assertSame('/c1/a.html', $top[0]['path']);
        $this->assertSame(2, (int)$top[0]['hits']);
        $this->assertSame(2, (int)$top[0]['visitors']);
        $this->assertCount(3, $top);
    }

    public function testRangeFromPreset(): void
    {
        $r = analyticsRange('30d', null, null, '2026-08-15');
        $this->assertSame(['2026-07-17', '2026-08-15'], [$r['from'], $r['to']]);
        $r = analyticsRange('all', null, null, '2026-08-15');
        $this->assertSame('1970-01-01', $r['from']);
        $r = analyticsRange('custom', '2026-01-01', '2026-01-31', '2026-08-15');
        $this->assertSame(['2026-01-01', '2026-01-31'], [$r['from'], $r['to']]);
        $r = analyticsRange('custom', 'garbage', null, '2026-08-15');
        $this->assertSame('30d', $r['preset'], 'invalid custom falls back to the default preset');
    }
}
