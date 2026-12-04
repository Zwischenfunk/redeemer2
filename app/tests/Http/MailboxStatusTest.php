<?php

namespace App\Tests\Http;

use App\Mailbox\DbalVerifyCache;
use App\Mailbox\Verdict;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * PAR-MAIL-01..03: the JSON endpoint of the mailbox status, through nginx and PHP-FPM (APP_ENV=prod).
 * The real probe code runs here. The stack has no route to the internet, so an address of the reserved TLD `.invalid`
 * ends deterministically in code 994 (no mail host found) and no mail server is ever contacted.
 */
final class MailboxStatusTest extends HttpStackTestCase
{
    private const PATH = '/mailbox-status';
    private const UNKNOWN_DOMAIN = 'someone@nxdomain.invalid';

    /** The CSRF token the home page hands to the status script. */
    private function token(Browser $browser): string
    {
        $html = $browser->get('/')->getContent(false);
        self::assertSame(1, preg_match('/<span data-mail-status [^>]*data-token="([^"]+)"/', $html, $match), 'The home page must carry the mailbox status token.');

        return $match[1];
    }

    /** @param array<string, string|list<string>> $fields */
    private function ask(Browser $browser, array $fields, ?string $token = null): ResponseInterface
    {
        return $browser->post(self::PATH, $fields + ['_csrf_token' => $token ?? $this->token($browser)]);
    }

    /** @return array<string, mixed> */
    private function json(ResponseInterface $response): array
    {
        $decoded = json_decode($response->getContent(false), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    /** @return array<string, mixed>|null */
    private function stored(string $address): ?array
    {
        $row = $this->db()->fetchAssociative('SELECT code, ca, text FROM verify WHERE hash = ?', [md5($address)]);

        return false === $row ? null : $row;
    }

    /** PAR-MAIL-01 */
    public function testAnonymousVisitorGetsStatus401WithoutProbe(): void
    {
        $response = (new Browser())->post(self::PATH, ['m' => self::UNKNOWN_DOMAIN]);

        self::assertSame(401, $response->getStatusCode());
        self::assertSame('{"error":"login required"}', $response->getContent(false));
        self::assertStringContainsString('application/json', $response->getHeaders(false)['content-type'][0]);
        self::assertNull($this->stored(self::UNKNOWN_DOMAIN));
    }

    /** PAR-MAIL-01 */
    public function testInvalidOrMissingCsrfTokenGetsStatus403WithoutProbe(): void
    {
        $browser = $this->loggedIn('testuser');
        foreach ([['m' => self::UNKNOWN_DOMAIN, '_csrf_token' => 'wrong'], ['m' => self::UNKNOWN_DOMAIN]] as $fields) {
            $response = $browser->post(self::PATH, $fields);

            self::assertSame(403, $response->getStatusCode());
            self::assertSame('{"error":"invalid csrf token"}', $response->getContent(false));
        }
        self::assertNull($this->stored(self::UNKNOWN_DOMAIN));
    }

    /** PAR-MAIL-01 */
    public function testTokenOfAnotherSessionIsRefused(): void
    {
        $token = $this->token($this->loggedIn('testuser'));

        $response = $this->ask($this->loggedIn('testuser'), ['m' => self::UNKNOWN_DOMAIN], $token);

        self::assertSame(403, $response->getStatusCode());
    }

    /** PAR-MAIL-01 */
    public function testTokenOfAnotherFormIsRefused(): void
    {
        $browser = $this->loggedIn('testadmin');
        $token = $browser->tokenFrom('/?section=member&action=search', 'member-search');

        self::assertSame(403, $this->ask($browser, ['m' => self::UNKNOWN_DOMAIN], $token)->getStatusCode());
    }

    /** PAR-MAIL-01 */
    public function testMissingEmptyOrNonTextAddressGetsStatus400(): void
    {
        $browser = $this->loggedIn('testuser');
        $token = $this->token($browser);
        foreach ([[], ['m' => ''], ['i' => 'x'], ['m' => ['a@example.net']]] as $fields) {
            $response = $this->ask($browser, $fields, $token);

            self::assertSame(400, $response->getStatusCode());
            self::assertSame('{"error":"missing address"}', $response->getContent(false));
        }
    }

    /** PAR-MAIL-01: the legacy GET variant is gone (A-1) */
    public function testOtherMethodsGetStatus405(): void
    {
        $browser = $this->loggedIn('testuser');

        foreach (['GET', 'PUT', 'DELETE'] as $method) {
            $response = $browser->request($method, self::PATH.'?m='.urlencode(self::UNKNOWN_DOMAIN));
            self::assertSame(405, $response->getStatusCode(), $method);
            self::assertSame(['POST'], array_map('trim', explode(',', $response->getHeaders(false)['allow'][0])), $method);
        }
        self::assertNull($this->stored(self::UNKNOWN_DOMAIN));
    }

    /** PAR-MAIL-02 */
    public function testFormatFailureIsCode000AndNeverStored(): void
    {
        $browser = $this->loggedIn('testuser');
        $before = (int) $this->db()->fetchOne('SELECT count(*) FROM verify');

        $response = $this->ask($browser, ['m' => 'not an address', 'i' => 'mail-3']);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            '{"mail":"not an address","code":"000","formatvalidation":false,"verbose":"falsches E-Mail Format","id":"mail-3","ca":"0"}',
            $response->getContent(false),
        );
        self::assertSame($before, (int) $this->db()->fetchOne('SELECT count(*) FROM verify'));
    }

    /** PAR-MAIL-02 */
    public function testAnswerKeepsKeyOrderAndTypes(): void
    {
        $answer = $this->json($this->ask($this->loggedIn('testuser'), ['m' => self::UNKNOWN_DOMAIN, 'i' => 'row-3']));

        self::assertSame(['mail', 'code', 'formatvalidation', 'verbose', 'id', 'ca'], array_keys($answer));
        self::assertSame(self::UNKNOWN_DOMAIN, $answer['mail']);
        self::assertSame('994', $answer['code']);
        self::assertTrue($answer['formatvalidation']);
        self::assertIsString($answer['verbose']);
        self::assertSame('row-3', $answer['id']);
        self::assertSame('0', $answer['ca']);
    }

    /** PAR-MAIL-02: the id is optional and echoed as an empty text */
    public function testMissingIdIsEchoedAsEmptyText(): void
    {
        $answer = $this->json($this->ask($this->loggedIn('testuser'), ['m' => 'broken']));

        self::assertSame('', $answer['id']);
    }

    /** PAR-MAIL-01: every answer names the version of the status contract in a header; the JSON keys stay the legacy ones */
    public function testEveryAnswerNamesTheContractVersion(): void
    {
        $browser = $this->loggedIn('testuser');
        $responses = [
            'answer' => $this->ask($browser, ['m' => 'broken']),
            'missing address' => $this->ask($browser, []),
            'bad token' => $browser->post(self::PATH, ['m' => 'broken', '_csrf_token' => 'wrong']),
            'not logged in' => (new Browser())->post(self::PATH, ['m' => 'broken']),
        ];

        foreach ($responses as $name => $response) {
            self::assertSame(['2'], $response->getHeaders(false)['mailbox-status-contract'] ?? null, $name);
        }
    }

    /** PAR-MAIL-01 */
    public function testAnswerIsNotCacheable(): void
    {
        $response = $this->ask($this->loggedIn('testuser'), ['m' => 'broken']);

        self::assertStringContainsString('application/json', $response->getHeaders(false)['content-type'][0]);
        $cacheControl = $response->getHeaders(false)['cache-control'][0];
        self::assertStringContainsString('no-store', $cacheControl);
        self::assertStringContainsString('private', $cacheControl);
    }

    /** PAR-MAIL-03 */
    public function testFreshDatabaseRowIsServedWithoutProbe(): void
    {
        (new DbalVerifyCache($this->db()))->store('cached@example.test', new Verdict('250', '250 2.1.5 Ok', '550'));
        $today = (string) $this->db()->fetchOne("SELECT to_char(now(), 'dd.mm.yyyy')");

        $response = $this->ask($this->loggedIn('testuser'), ['m' => 'cached@example.test', 'i' => 'mail-3']);

        self::assertSame(
            '{"mail":"cached@example.test","code":"250","formatvalidation":true,"verbose":"'.$today.': 250 2.1.5 Ok","id":"mail-3","ca":"550"}',
            $response->getContent(false),
        );
    }

    /** PAR-MAIL-01: the legacy path `verifymail.php` is not mapped (A-6, A-8) */
    public function testLegacyPathIsGone(): void
    {
        $browser = $this->loggedIn('testuser');
        $token = $this->token($browser);

        self::assertSame(404, $browser->post('/verifymail.php?id=mail-3', ['m' => self::UNKNOWN_DOMAIN, 'i' => 'mail-3', '_csrf_token' => $token])->getStatusCode());
        self::assertSame(404, $browser->get('/verifymail.php?m=someone%40nxdomain.invalid&i=mail-3')->getStatusCode());
        self::assertNull($this->stored(self::UNKNOWN_DOMAIN));
    }

    /** PAR-MAIL-01: the legacy script let every member force a new probe with `f=1`; the browser endpoint has no such switch */
    public function testNoParameterForcesANewProbe(): void
    {
        (new DbalVerifyCache($this->db()))->store('cached@example.test', new Verdict('250', '250 2.1.5 Ok', '550'));

        foreach (['f', 'force', 'forcesmtp'] as $name) {
            $answer = $this->json($this->ask($this->loggedIn('testuser'), ['m' => 'cached@example.test', $name => '1']));

            self::assertSame('250', $answer['code'], $name);
            self::assertSame('250', (string) $this->stored('cached@example.test')['code'], $name);
        }
    }

    /** PAR-MAIL-03: a failed lookup in the stack is stored like any other answer (legacy behaviour) */
    public function testUnknownMailHostIsCode994AndStored(): void
    {
        $answer = $this->json($this->ask($this->loggedIn('testuser'), ['m' => self::UNKNOWN_DOMAIN]));

        self::assertSame('994', $answer['code']);
        self::assertTrue($answer['formatvalidation']);
        self::assertSame('994', (string) $this->stored(self::UNKNOWN_DOMAIN)['code']);
    }

    /** PAR-MAIL-01: no second URL decoding; the legacy script turned a plus sign into a blank */
    public function testPlusSignInTheAddressSurvives(): void
    {
        $answer = $this->json($this->ask($this->loggedIn('testuser'), ['m' => 'a+b@nxdomain.invalid']));

        self::assertSame('a+b@nxdomain.invalid', $answer['mail']);
        self::assertSame('994', $answer['code']);
    }

    /** PAR-MAIL-01: the session is released before the probe and opened again to remember the answer */
    public function testSecondAskInTheSameSessionIsAnsweredFromTheSessionMemory(): void
    {
        $browser = $this->loggedIn('testuser');
        $token = $this->token($browser);

        $first = $this->json($this->ask($browser, ['m' => self::UNKNOWN_DOMAIN], $token));
        $second = $this->json($this->ask($browser, ['m' => self::UNKNOWN_DOMAIN], $token));

        self::assertStringNotContainsString('Cached: ', $first['verbose']);
        self::assertSame('Cached: '.$first['verbose'], $second['verbose']);
        self::assertSame('994', $second['code']);
    }

    /** PAR-MAIL-03: another session has no short-term memory of the address and reads the database */
    public function testOtherSessionIsAnsweredFromTheDatabaseWithTheDateOfTheCheck(): void
    {
        $this->ask($this->loggedIn('testuser'), ['m' => self::UNKNOWN_DOMAIN]);
        $today = (string) $this->db()->fetchOne("SELECT to_char(now(), 'dd.mm.yyyy')");

        $answer = $this->json($this->ask($this->loggedIn('testsuper'), ['m' => self::UNKNOWN_DOMAIN]));

        self::assertStringStartsWith($today.': ', $answer['verbose']);
        self::assertSame('994', $answer['code']);
    }

    /** PAR-MAIL-01: any member may ask about any address (legacy parity) */
    public function testAnyMemberMayAskAboutAnyAddress(): void
    {
        $answer = $this->json($this->ask($this->loggedIn('testplain'), ['m' => 'testowner2@example.test']));

        self::assertSame('testowner2@example.test', $answer['mail']);
        self::assertTrue($answer['formatvalidation']);
    }
}
