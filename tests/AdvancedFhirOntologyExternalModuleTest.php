<?php

namespace AEHRC\AdvancedFhirOntologyExternalModule;

use PHPUnit\Framework\TestCase;

final class AdvancedFhirOntologyExternalModuleTest extends TestCase
{
    private AdvancedFhirOntologyExternalModule $module;

    protected function setUp(): void
    {
        // OntologyManager is a process-wide singleton in the real framework too;
        // reset so each test starts with no provider registered.
        \OntologyManager::resetForTests();
        $this->module = new AdvancedFhirOntologyExternalModule();
        FakeHttpTransport::reset();
        $_SESSION = [];
        \REDCap::$getDataDictionaryCallCount = 0;
        \REDCap::$dataDictionary = [];
        unset($_GET['field'], $_GET['pid']);
        $GLOBALS['Proj'] = null;
    }

    /** Minimal valid category row; each test overrides only what it cares about. */
    private function category(array $overrides = []): array
    {
        return array_merge([
            'ontology-id' => 'test-cat',
            'ontology-name' => 'Test Category',
            'code-template' => '${CODE}',
            'display-template' => '${DISPLAY}',
            'fhir-display-language' => '',
            'return-no-result' => false,
            'no-result-label' => '',
            'no-result-code' => '',
            'fhir-api-url' => 'https://example.test/fhir',
            'authentication-type' => 'none',
            'valueset-type' => 'url',
            'valueset' => 'http://example.test/vs',
            'priority-codes' => '',
            'priority-max-fetch' => '',
            'banned-codes' => '',
        ], $overrides);
    }

    // --- registration with OntologyManager ---

    public function testCreatingTheModuleRegistersNothing(): void
    {
        $this->assertSame([], \OntologyManager::getOntologyManager()->providers);
    }

    public function testEveryPageHookRegistersTheProviderOnce(): void
    {
        $this->module->redcap_every_page_before_render(1);
        $this->module->redcap_every_page_before_render(1);

        $this->assertSame(
            [$this->module->getServicePrefix() => $this->module],
            \OntologyManager::getOntologyManager()->providers
        );
    }

    // --- getFhirTimeout() ---

    public function testFhirTimeoutDefaultsWhenSettingBlank(): void
    {
        $this->assertSame(FhirRequestPolicy::DEFAULT_TIMEOUT, $this->module->getFhirTimeout());
    }

    public function testFhirTimeoutDefaultsWhenSettingNotNumeric(): void
    {
        $this->module->systemSettings['fhir-timeout'] = 'not-a-number';
        $this->assertSame(FhirRequestPolicy::DEFAULT_TIMEOUT, $this->module->getFhirTimeout());
    }

    public function testFhirTimeoutDefaultsWhenSettingZeroOrNegative(): void
    {
        $this->module->systemSettings['fhir-timeout'] = '0';
        $this->assertSame(FhirRequestPolicy::DEFAULT_TIMEOUT, $this->module->getFhirTimeout());

        $this->module->systemSettings['fhir-timeout'] = '-5';
        $this->assertSame(FhirRequestPolicy::DEFAULT_TIMEOUT, $this->module->getFhirTimeout());
    }

    public function testFhirTimeoutUsesConfiguredValue(): void
    {
        $this->module->systemSettings['fhir-timeout'] = '25';
        $this->assertSame(25, $this->module->getFhirTimeout());
    }

    // --- getClientCredentialsToken() ---
    // Regression coverage for three real historical bugs in this method: the
    // '+' vs '.' string-concatenation crash, the expires_in seconds-vs-ms bug,
    // and the PHP 8 TypeError on a non-JSON/failed response.

    public function testTokenIsFetchedCachedAndExpiryIsInSecondsNotMilliseconds(): void
    {
        FakeHttpTransport::$response = json_encode(['access_token' => 'tok-1', 'expires_in' => 3600]);

        $before = time();
        $token = $this->module->getClientCredentialsToken('cat', 'https://example.test/token', 'id', 'secret');
        $after = time();

        $this->assertSame('tok-1', $token);
        $this->assertCount(1, FakeHttpTransport::$calls, 'should fetch a token on first call');

        // Regression: expires_in (seconds) was previously multiplied by 1000,
        // caching a 3600s token for ~41 days instead of ~1 hour. The cache key is
        // a hash of endpoint+clientId (see testDifferentClientIdsOnTheSameTokenEndpointDoNotShareACachedToken),
        // so it's found by scanning $_SESSION for the one *_TOKEN_EXPIRES key
        // this test itself just created, rather than asserting its literal name.
        $expireKeys = array_filter(array_keys($_SESSION), fn($k) => str_starts_with($k, 'ADVFHIR_') && str_ends_with($k, '_TOKEN_EXPIRES'));
        $this->assertCount(1, $expireKeys);
        $expireKey = reset($expireKeys);
        $this->assertGreaterThanOrEqual($before + 3600 - 60, $_SESSION[$expireKey]);
        $this->assertLessThanOrEqual($after + 3600, $_SESSION[$expireKey]);
    }

    public function testATokenThatIsNotAValidBearerTokenIsRefusedAndNotCached(): void
    {
        // (it would go into an Authorization header on every FHIR request: a CR/LF could inject headers)
        FakeHttpTransport::$response = json_encode(['access_token' => "tok\r\nX-Injected: 1", 'expires_in' => 3600]);

        $this->assertFalse($this->module->getClientCredentialsToken('cat', 'https://example.test/token', 'id', 'secret'));
        $cached = array_filter(array_keys($_SESSION), fn($k) => str_starts_with($k, 'ADVFHIR_'));
        $this->assertSame([], array_values($cached), 'nothing is cached for a refused token');
    }

    public function testACachedTokenThatCannotGoInAHeaderIsFetchedAgain(): void
    {
        // (e.g. cached before the check came in)
        $suffix = hash('sha256', "https://example.test/token\0id\0secret");
        $_SESSION['ADVFHIR_' . $suffix . '_TOKEN'] = "old\r\nX-Injected: 1";
        $_SESSION['ADVFHIR_' . $suffix . '_TOKEN_EXPIRES'] = time() + 3600;
        FakeHttpTransport::$response = json_encode(['access_token' => 'tok-new', 'expires_in' => 3600]);

        $this->assertSame('tok-new', $this->module->getClientCredentialsToken('cat', 'https://example.test/token', 'id', 'secret'));
        $this->assertCount(1, FakeHttpTransport::$calls, 'a fresh token was fetched');
    }

    public function testTheSettingsCheckReportsATokenThatCannotGoInAHeader(): void
    {
        $settings = [
            'ontology-id' => ['ont'], 'ontology-name' => ['Ontology'], 'code-template' => [''], 'display-template' => [''],
            'return-no-result' => [false], 'no-result-label' => [''], 'no-result-code' => [''],
            'fhir-api-url' => ['https://example.test/fhir'], 'authentication-type' => ['cc'],
            'cc-token-endpoint' => ['https://example.test/token'], 'cc-client-id' => ['id'], 'cc-client-secret' => ['secret'],
            'basic-user-id' => [''], 'basic-user-password' => [''], 'valueset-type' => ['url'],
            'valueset' => ['http://example.test/vs'], 'priority-codes' => [''], 'priority-max-fetch' => [''], 'banned-codes' => [''],
        ];
        FakeHttpTransport::$response = json_encode(['access_token' => "tok\r\nX-Injected: 1"]);
        $this->assertStringContainsString("can't be sent in a header", (string) $this->module->validateSettings($settings));

        FakeHttpTransport::reset();
        FakeHttpTransport::$response = json_encode(['access_token' => 'tok-1']);
        $this->assertStringNotContainsString("can't be sent in a header", (string) $this->module->validateSettings($settings));
    }

    public function testTheSettingsCheckShowsAResponseWithoutATokenEscapedAndBounded(): void
    {
        $settings = [
            'ontology-id' => ['ont'], 'ontology-name' => ['Ontology'], 'code-template' => [''], 'display-template' => [''],
            'return-no-result' => [false], 'no-result-label' => [''], 'no-result-code' => [''],
            'fhir-api-url' => ['https://example.test/fhir'], 'authentication-type' => ['cc'],
            'cc-token-endpoint' => ['https://example.test/token'], 'cc-client-id' => ['id'], 'cc-client-secret' => ['secret'],
            'basic-user-id' => [''], 'basic-user-password' => [''], 'valueset-type' => ['url'],
            'valueset' => ['http://example.test/vs'], 'priority-codes' => [''], 'priority-max-fetch' => [''], 'banned-codes' => [''],
        ];
        FakeHttpTransport::$response = json_encode(['note' => '<script>alert(1)</script>' . str_repeat('x', 2000)]);
        $errors = (string) $this->module->validateSettings($settings);
        $this->assertStringContainsString('no access_token in the response', $errors);
        $this->assertStringNotContainsString('<script>', $errors);
        $this->assertLessThan(1500, strlen($errors), 'the response is bounded');
    }

    public function testDifferentClientIdsOnTheSameTokenEndpointDoNotShareACachedToken(): void
    {
        // Regression: the cache key used to be keyed by token endpoint alone, so
        // a second category authenticating against the same endpoint with a
        // different client ID would silently be handed the first category's
        // cached token - a real cross-category identity/authorization mix-up,
        // not just a cache-efficiency bug.
        FakeHttpTransport::$response = json_encode(['access_token' => 'tok-for-client-a', 'expires_in' => 3600]);
        $tokenA = $this->module->getClientCredentialsToken('cat-a', 'https://example.test/token', 'client-a', 'secret-a');
        $this->assertCount(1, FakeHttpTransport::$calls);

        FakeHttpTransport::$response = json_encode(['access_token' => 'tok-for-client-b', 'expires_in' => 3600]);
        $tokenB = $this->module->getClientCredentialsToken('cat-b', 'https://example.test/token', 'client-b', 'secret-b');

        $this->assertSame('tok-for-client-a', $tokenA);
        $this->assertSame('tok-for-client-b', $tokenB);
        $this->assertCount(2, FakeHttpTransport::$calls, 'a different client ID must trigger its own fetch, not reuse the other client\'s cached token');
    }

    public function testSameClientIdWithDifferentSecretsOnTheSameTokenEndpointDoNotShareACachedToken(): void
    {
        // Regression: the client ID alone isn't enough either - two categories
        // configured with the same client ID but a different secret (e.g. a
        // mistyped or partially-rotated secret) must not share a token. If they
        // did, the second category's own secret would never actually be
        // exercised, and its misconfiguration would silently succeed off the
        // back of the first category's valid credentials instead of surfacing
        // as an auth failure.
        FakeHttpTransport::$response = json_encode(['access_token' => 'tok-for-secret-a', 'expires_in' => 3600]);
        $tokenA = $this->module->getClientCredentialsToken('cat-a', 'https://example.test/token', 'shared-client', 'secret-a');
        $this->assertCount(1, FakeHttpTransport::$calls);

        FakeHttpTransport::$response = json_encode(['access_token' => 'tok-for-secret-b', 'expires_in' => 3600]);
        $tokenB = $this->module->getClientCredentialsToken('cat-b', 'https://example.test/token', 'shared-client', 'secret-b');

        $this->assertSame('tok-for-secret-a', $tokenA);
        $this->assertSame('tok-for-secret-b', $tokenB);
        $this->assertCount(2, FakeHttpTransport::$calls, 'a different secret must trigger its own fetch, not reuse the other category\'s cached token');
    }

    public function testCachedUnexpiredTokenIsReusedWithoutRefetching(): void
    {
        FakeHttpTransport::$response = json_encode(['access_token' => 'tok-1', 'expires_in' => 3600]);
        $this->module->getClientCredentialsToken('cat', 'https://example.test/token', 'id', 'secret');
        $this->assertCount(1, FakeHttpTransport::$calls);

        $token = $this->module->getClientCredentialsToken('cat', 'https://example.test/token', 'id', 'secret');

        $this->assertSame('tok-1', $token);
        $this->assertCount(1, FakeHttpTransport::$calls, 'a cached, unexpired token must not trigger a second fetch');
    }

    public function testMalformedResponseDoesNotCrashAndReturnsFalse(): void
    {
        // Not valid JSON - decodes to null, and array_key_exists(null) is a
        // fatal TypeError on PHP 8 if the is_array() guard regresses.
        FakeHttpTransport::$response = 'not json';

        $token = $this->module->getClientCredentialsToken('cat', 'https://example.test/token', 'id', 'secret');

        $this->assertFalse($token);
    }

    public function testFailedHttpCallDoesNotCrashAndReturnsFalse(): void
    {
        FakeHttpTransport::$response = false;

        $token = $this->module->getClientCredentialsToken('cat', 'https://example.test/token', 'id', 'secret');

        $this->assertFalse($token);
    }

    // --- searchOntology() ---

    public function testSearchOntologyReturnsEmptyForUnknownCategory(): void
    {
        $this->module->subSettings['site-category-list'] = [$this->category()];

        $results = $this->module->searchOntology('does-not-exist', 'term', 20);

        $this->assertSame([], $results);
    }

    public function testSearchOntologyReturnsConfiguredNoResultFallbackForKnownEmptyCategory(): void
    {
        $this->module->subSettings['site-category-list'] = [$this->category([
            'return-no-result' => true,
            'no-result-label' => 'No Results Found',
            'no-result-code' => '_NRF_',
        ])];
        FakeHttpTransport::$response = json_encode(['expansion' => ['contains' => []]]);

        $results = $this->module->searchOntology('test-cat', 'term', 20);

        // Distinguishes this from the unknown-category case above: a *known*
        // category with zero real matches should still get its configured
        // fallback, not just an empty result.
        $this->assertSame(['_NRF_' => 'No Results Found'], $results);
    }

    public function testSearchOntologySkipsEntriesWithNoCodeAndDefaultsMissingDisplayToCode(): void
    {
        $this->module->subSettings['site-category-list'] = [$this->category()];
        FakeHttpTransport::$response = json_encode([
            'expansion' => [
                'contains' => [
                    ['system' => 'http://example.test', 'display' => 'Has Everything'],
                    ['code' => 'C1', 'system' => 'http://example.test'],
                ],
            ],
        ]);

        $results = $this->module->searchOntology('test-cat', 'term', 20);

        // The entry with no 'code' at all must be skipped, not templated in as "|system".
        $this->assertCount(1, $results);
        $this->assertArrayHasKey('C1', $results);
        // Missing 'display' falls back to the code, per the null-safety fix.
        $this->assertSame('C1', $results['C1']);
    }

    public function testSearchOntologyFiltersBannedCodes(): void
    {
        $this->module->subSettings['site-category-list'] = [$this->category(['banned-codes' => "C1\nC2"])];
        FakeHttpTransport::$response = json_encode([
            'expansion' => [
                'contains' => [
                    ['code' => 'C1', 'system' => 'sys', 'display' => 'Banned'],
                    ['code' => 'C3', 'system' => 'sys', 'display' => 'Allowed'],
                ],
            ],
        ]);

        $results = $this->module->searchOntology('test-cat', 'term', 20);

        $this->assertArrayNotHasKey('C1', $results);
        $this->assertArrayHasKey('C3', $results);
    }

    public function testSearchOntologyAddsPriorityMaxFetchToTheRequestedCount(): void
    {
        $this->module->subSettings['site-category-list'] = [$this->category(['priority-max-fetch' => '5'])];
        FakeHttpTransport::$response = json_encode(['expansion' => ['contains' => []]]);

        $this->module->searchOntology('test-cat', 'term', 20);

        $this->assertCount(1, FakeHttpTransport::$calls);
        parse_str(parse_url(FakeHttpTransport::$calls[0]['url'], PHP_URL_QUERY), $query);
        $this->assertSame('25', $query['count'], 'result_limit (20) + priority-max-fetch (5) should be requested');
    }

    public function testSearchOntologyUrlRequestSendsCountNotUnderscoreCount(): void
    {
        // $expand is a FHIR *operation*, not a plain resource search - its count
        // parameter is 'count', not '_count' (the REST search-result modifier
        // used by plain searches). Confirmed live: Ontoserver silently ignores
        // '_count' here rather than rejecting the request, so it has no effect.
        $this->module->subSettings['site-category-list'] = [$this->category()];
        FakeHttpTransport::$response = json_encode(['expansion' => ['contains' => []]]);

        $this->module->searchOntology('test-cat', 'term', 20);

        parse_str(parse_url(FakeHttpTransport::$calls[0]['url'], PHP_URL_QUERY), $query);
        $this->assertArrayHasKey('count', $query);
        $this->assertArrayNotHasKey('_count', $query);
    }

    public function testSearchOntologyJsonRequestSendsCountNotUnderscoreCount(): void
    {
        $this->module->subSettings['site-category-list'] = [$this->category([
            'valueset-type' => 'resource',
            'valueset' => json_encode(['resourceType' => 'ValueSet']),
        ])];
        FakeHttpTransport::$response = json_encode(['expansion' => ['contains' => []]]);

        $this->module->searchOntology('test-cat', 'term', 20);

        $sentParams = json_decode(FakeHttpTransport::$calls[0]['params'], true);
        $names = array_column($sentParams['parameter'], 'name');
        $this->assertContains('count', $names);
        $this->assertNotContains('_count', $names);
    }

    // --- return-all ---
    // Without this option, an entry matching none of the search words is
    // dropped entirely by the FHIR server's own filter - fine for a large
    // list, but for a short, fully-enumerated one (e.g. a frequency scale) it
    // means a user must already know a value's exact wording to find it at
    // all. With it set, the filter is omitted from the request (fetching the
    // full/default expansion instead) and matches are ranked locally.

    public function testSearchOntologyReturnAllOmitsFilterFromUrlRequest(): void
    {
        $this->module->subSettings['site-category-list'] = [$this->category(['return-all' => true])];
        FakeHttpTransport::$response = json_encode(['expansion' => ['contains' => []]]);

        $this->module->searchOntology('test-cat', 'term', 20);

        parse_str(parse_url(FakeHttpTransport::$calls[0]['url'], PHP_URL_QUERY), $query);
        $this->assertArrayNotHasKey('filter', $query);
    }

    public function testSearchOntologyReturnAllOmitsFilterFromJsonRequest(): void
    {
        $this->module->subSettings['site-category-list'] = [$this->category([
            'return-all' => true,
            'valueset-type' => 'resource',
            'valueset' => json_encode(['resourceType' => 'ValueSet']),
        ])];
        FakeHttpTransport::$response = json_encode(['expansion' => ['contains' => []]]);

        $this->module->searchOntology('test-cat', 'term', 20);

        $sentParams = json_decode(FakeHttpTransport::$calls[0]['params'], true);
        $names = array_column($sentParams['parameter'], 'name');
        $this->assertNotContains('filter', $names);
    }

    public function testSearchOntologyWithoutReturnAllStillSendsFilter(): void
    {
        $this->module->subSettings['site-category-list'] = [$this->category()];
        FakeHttpTransport::$response = json_encode(['expansion' => ['contains' => []]]);

        $this->module->searchOntology('test-cat', 'term', 20);

        parse_str(parse_url(FakeHttpTransport::$calls[0]['url'], PHP_URL_QUERY), $query);
        $this->assertSame('term', $query['filter']);
    }

    public function testSearchOntologyWithoutReturnAllPreservesServerOrderEvenForNonSubstringMatches(): void
    {
        // Regression: the match-key ranking must only apply when return-all is
        // set. The real FHIR server's filter doesn't do literal substring
        // matching (e.g. filter=heart attack legitimately returns "Myocardial
        // infarction", its real synonym, with no literal "heart"/"attack" in
        // the display) - applying stripos()-based ranking unconditionally
        // would demote a legitimately-relevant server match behind a less
        // relevant one that merely contains the literal substring, silently
        // degrading the server's own relevance ranking for every normal
        // search, not just return-all's.
        $this->module->subSettings['site-category-list'] = [$this->category()];
        FakeHttpTransport::$response = json_encode([
            'expansion' => [
                'contains' => [
                    ['code' => 'C1', 'system' => 'sys', 'display' => 'Myocardial infarction'],
                    ['code' => 'C2', 'system' => 'sys', 'display' => 'Fear of heart attack'],
                ],
            ],
        ]);

        $results = $this->module->searchOntology('test-cat', 'heart attack', 20);

        // Server-returned order must be preserved - C1 first, despite not
        // containing the literal search term anywhere.
        $this->assertSame(['C1', 'C2'], array_keys($results));
    }

    public function testSearchOntologyReturnAllRanksMatchesFirst(): void
    {
        $this->module->subSettings['site-category-list'] = [$this->category(['return-all' => true])];
        FakeHttpTransport::$response = json_encode([
            'expansion' => [
                'contains' => [
                    ['code' => 'C1', 'system' => 'sys', 'display' => 'Never'],
                    ['code' => 'C2', 'system' => 'sys', 'display' => 'Rarely'],
                    ['code' => 'C3', 'system' => 'sys', 'display' => 'Weekly'],
                ],
            ],
        ]);

        $results = $this->module->searchOntology('test-cat', 'week', 20);

        // 'week' only matches "Weekly" - it must sort first despite not
        // being the first entry the server returned, with the rest keeping
        // their original relative order after it.
        $this->assertSame(['C3', 'C1', 'C2'], array_keys($results));
    }

    public function testSearchOntologyReturnAllStillPrioritizesPriorityCodesFirst(): void
    {
        $this->module->subSettings['site-category-list'] = [$this->category([
            'return-all' => true,
            'priority-codes' => 'C2',
        ])];
        FakeHttpTransport::$response = json_encode([
            'expansion' => [
                'contains' => [
                    ['code' => 'C1', 'system' => 'sys', 'display' => 'Weekly'],
                    ['code' => 'C2', 'system' => 'sys', 'display' => 'Monthly'],
                ],
            ],
        ]);

        // Search term matches C1's display ("Weekly") but C2 is the priority code.
        $results = $this->module->searchOntology('test-cat', 'week', 20);

        // Priority (C2) must still sort first, even though it doesn't match the term.
        $this->assertSame(['C2', 'C1'], array_keys($results));
    }

    public function testSearchOntologyThreadsConfiguredTimeoutIntoTheHttpCall(): void
    {
        $this->module->systemSettings['fhir-timeout'] = '7';
        $this->module->subSettings['site-category-list'] = [$this->category()];
        FakeHttpTransport::$response = json_encode(['expansion' => ['contains' => []]]);

        $this->module->searchOntology('test-cat', 'term', 20);

        $this->assertCount(1, FakeHttpTransport::$calls);
        $this->assertSame(7, FakeHttpTransport::$calls[0]['timeout']);
    }

    // --- true end-to-end request timeout ---
    // REDCap core's http_get()/http_post() only ever set curl's *connect*
    // timeout (confirmed by reading Config/init_functions.php) - a server that
    // accepts the connection and then stalls could still hold a web server
    // process open indefinitely. This module now makes its own curl calls
    // instead of delegating to core's, specifically to also set CURLOPT_TIMEOUT.

    public function testHttpGetSetsBothConnectAndTotalTimeout(): void
    {
        $this->module->systemSettings['fhir-timeout'] = '7';
        FakeHttpTransport::$response = 'ok';

        $this->module->httpGet('https://example.test/fhir/metadata', ['User-Agent: Redcap'], 'https://example.test/fhir');

        $this->assertCount(1, FakeHttpTransport::$calls);
        $this->assertSame(7, FakeHttpTransport::$calls[0]['timeout'], 'connect timeout');
        $this->assertSame(7, FakeHttpTransport::$calls[0]['total_timeout'], 'the new end-to-end timeout');
    }

    public function testHttpPostSetsBothConnectAndTotalTimeout(): void
    {
        $this->module->systemSettings['fhir-timeout'] = '7';
        FakeHttpTransport::$response = 'ok';

        $this->module->httpPost(
            'https://example.test/fhir/ValueSet/$expand',
            '{}',
            'application/json',
            ['User-Agent: Redcap'],
            'https://example.test/fhir'
        );

        $this->assertCount(1, FakeHttpTransport::$calls);
        $this->assertSame(7, FakeHttpTransport::$calls[0]['timeout'], 'connect timeout');
        $this->assertSame(7, FakeHttpTransport::$calls[0]['total_timeout'], 'the new end-to-end timeout');
    }

    public function testHttpPostSendsContentTypeHeaderAlongsideCustomHeaders(): void
    {
        // Regression: REDCap core's own http_post() sets CURLOPT_HTTPHEADER for
        // the content-type header, then - if custom headers are also present -
        // overwrites it entirely with just those (curl_setopt() replaces, not
        // merges), silently dropping the content-type header. This module's
        // curlPostWithTotalTimeout() builds the header list once instead.
        FakeHttpTransport::$response = 'ok';

        $this->module->httpPost(
            'https://example.test/fhir/ValueSet/$expand',
            '{"resourceType":"Parameters"}',
            'application/json',
            ['User-Agent: Redcap'],
            'https://example.test/fhir'
        );

        $sentHeaders = FakeHttpTransport::$calls[0]['headers'];
        $this->assertContains('Content-Type: application/json', $sentHeaders);
        $this->assertContains('User-Agent: Redcap', $sentHeaders);
    }

    // --- circuit breaker / origin-scoping ---
    // Ported from redcap_fhir_ontology_provider, which received this hardening in
    // an earlier security audit that this sibling module never got - ported here
    // per-category (isCircuitOpen($category) etc.) rather than site-wide, since
    // this module lets each category point at a completely different FHIR
    // server: one category's dead server must not fail-fast every other
    // category's healthy one. FhirRequestPolicyTest covers the underlying pure
    // logic exhaustively; these confirm it's actually wired into this module.

    public function testCircuitClosedByDefault(): void
    {
        $this->assertFalse($this->module->isCircuitOpen('test-cat'));
    }

    public function testCircuitOpensAfterThreeFailuresForThatCategoryOnly(): void
    {
        $this->module->recordFhirFailure('test-cat');
        $this->module->recordFhirFailure('test-cat');
        $this->assertFalse($this->module->isCircuitOpen('test-cat'), 'two failures must not open the breaker');
        $this->module->recordFhirFailure('test-cat');
        $this->assertTrue($this->module->isCircuitOpen('test-cat'), 'three failures must open the breaker');

        // A different category's own breaker must be unaffected - one dead FHIR
        // server must not fail-fast every other category's healthy one.
        $this->assertFalse($this->module->isCircuitOpen('other-cat'));
    }

    public function testRecordFhirFailureIfSlowIgnoresFastFailures(): void
    {
        $this->module->systemSettings['fhir-timeout'] = '10';
        // 0.2s against a 10s timeout is nowhere near the 80% slow-call threshold.
        $this->module->recordFhirFailureIfSlow('test-cat', 0.2);
        $this->module->recordFhirFailureIfSlow('test-cat', 0.2);
        $this->module->recordFhirFailureIfSlow('test-cat', 0.2);
        $this->assertFalse($this->module->isCircuitOpen('test-cat'), 'fast (e.g. 4xx) failures must never trip the breaker');
    }

    public function testRecordFhirFailureIfSlowCountsSlowFailures(): void
    {
        $this->module->systemSettings['fhir-timeout'] = '10';
        $this->module->recordFhirFailureIfSlow('test-cat', 9.0);
        $this->module->recordFhirFailureIfSlow('test-cat', 9.0);
        $this->module->recordFhirFailureIfSlow('test-cat', 9.0);
        $this->assertTrue($this->module->isCircuitOpen('test-cat'));
    }

    public function testRecordFhirSuccessClearsFailureCount(): void
    {
        $this->module->recordFhirFailure('test-cat');
        $this->module->recordFhirFailure('test-cat');
        $this->module->recordFhirSuccess('test-cat');
        $this->module->recordFhirFailure('test-cat');
        $this->module->recordFhirFailure('test-cat');
        $this->assertFalse($this->module->isCircuitOpen('test-cat'), 'a success must reset the count, not just add to it');
    }

    public function testSearchOntologyFailsFastWithoutCallingHttpWhenBreakerOpen(): void
    {
        $this->module->recordFhirFailure('test-cat');
        $this->module->recordFhirFailure('test-cat');
        $this->module->recordFhirFailure('test-cat');
        $this->module->subSettings['site-category-list'] = [$this->category()];

        $results = $this->module->searchOntology('test-cat', 'term', 20);

        $this->assertSame([], $results);
        $this->assertCount(0, FakeHttpTransport::$calls, 'an open breaker must fail fast without dialing out');
    }

    public function testSearchOntologyDoesNotReturnNoResultFallbackWhenBreakerOpen(): void
    {
        // An open breaker is a fetch failure, not a genuine "no matches" result -
        // it must not be presented as one.
        $this->module->recordFhirFailure('test-cat');
        $this->module->recordFhirFailure('test-cat');
        $this->module->recordFhirFailure('test-cat');
        $this->module->subSettings['site-category-list'] = [$this->category([
            'return-no-result' => true,
            'no-result-label' => 'No Results Found',
            'no-result-code' => '_NRF_',
        ])];

        $results = $this->module->searchOntology('test-cat', 'term', 20);

        $this->assertSame([], $results);
    }

    public function testHttpGetRefusesUrlOutsideConfiguredBase(): void
    {
        FakeHttpTransport::$response = 'should never be reached';

        $result = $this->module->httpGet('https://evil.example.test/steal', ['User-Agent: Redcap'], 'https://example.test/fhir');

        $this->assertFalse($result);
        $this->assertCount(0, FakeHttpTransport::$calls, 'a disallowed URL must never reach the transport');
    }

    // --- getHideChoice() / getFieldAnnotation() ---
    // Regression coverage: an earlier version of getFieldAnnotation() (a) never
    // pulled $Proj in via `global $Proj;` at all, so the in-memory fast path
    // could never run (every request fell through to a full dictionary reload,
    // or silently found nothing if $_GET['pid'] wasn't set), and (b) read the
    // wrong key even when it did - $Proj->metadata[$field] stores the
    // annotation under the raw DB column name 'misc', not 'field_annotation'
    // (that name only exists in getDataDictionary()'s own returned array).
    // Confirmed live: @HIDECHOICE had silently never worked from a real
    // request despite being saved correctly, because of exactly this.

    public function testGetHideChoiceUsesInMemoryProjectMetadataFastPath(): void
    {
        $project = new \Project();
        $project->project_id = '17';
        $project->metadata['my_field']['misc'] = "@HIDECHOICE='A,B'";
        $GLOBALS['Proj'] = $project;
        $_GET['field'] = 'my_field';
        $_GET['pid'] = '17';

        $hidden = $this->module->getHideChoice();

        $this->assertSame(['A', 'B'], $hidden);
        $this->assertSame(0, \REDCap::$getDataDictionaryCallCount, 'the in-memory fast path must not fall through to getDataDictionary()');
    }

    public function testGetHideChoiceFallsBackToDataDictionaryWhenProjMismatchesRequestedPid(): void
    {
        $project = new \Project();
        $project->project_id = '17'; // a different project than requested
        $project->metadata['my_field']['misc'] = "@HIDECHOICE='WRONG'";
        $GLOBALS['Proj'] = $project;
        \REDCap::$dataDictionary = ['my_field' => ['field_annotation' => "@HIDECHOICE='A'"]];
        $_GET['field'] = 'my_field';
        $_GET['pid'] = '99';

        $hidden = $this->module->getHideChoice();

        $this->assertSame(['A'], $hidden);
        $this->assertSame(1, \REDCap::$getDataDictionaryCallCount);
    }

    public function testGetHideChoiceReturnsEmptyWhenNoFieldRequested(): void
    {
        $this->assertSame([], $this->module->getHideChoice());
    }

    // --- @ADVANCED-FHIR-ONTOLOGY-HIDECHOICE ---
    // A second, non-colliding tag name for the same purpose as @HIDECHOICE -
    // @HIDECHOICE is also REDCap's own built-in action tag (for a different
    // purpose, on real choice fields), so a module tag reusing that name can
    // never be registered in REDCap's own "@ Action Tags" popup.

    public function testGetHideChoiceRecognizesAdvancedFhirOntologyHideChoiceTag(): void
    {
        $project = new \Project();
        $project->metadata['my_field']['misc'] = "@ADVANCED-FHIR-ONTOLOGY-HIDECHOICE='X,Y'";
        $GLOBALS['Proj'] = $project;
        $_GET['field'] = 'my_field';

        $hidden = $this->module->getHideChoice();

        $this->assertSame(['X', 'Y'], $hidden);
    }

    public function testGetHideChoiceMergesBothTagNamesWhenBothPresent(): void
    {
        $project = new \Project();
        $project->metadata['my_field']['misc'] = "@HIDECHOICE='A' @ADVANCED-FHIR-ONTOLOGY-HIDECHOICE='B'";
        $GLOBALS['Proj'] = $project;
        $_GET['field'] = 'my_field';

        $hidden = $this->module->getHideChoice();

        $this->assertSame(['A', 'B'], $hidden);
    }

    // --- getOnlineDesignerSection() ---
    // Regression coverage for the js/online-designer.js extraction: this
    // method's heredoc was never exercised by any test before, so a broken
    // interpolation or an inline <script> creeping back in would only have
    // been caught by a manual browser check.

    public function testOnlineDesignerSectionLoadsExtractedJsFileNotInlineScript(): void
    {
        $html = $this->module->getOnlineDesignerSection();

        $this->assertStringContainsString('<script src="FAKE_MODULE_URL/js/online-designer.js"></script>', $html);
        $this->assertStringNotContainsString('function ADVFHIR_ontology_changed', $html);
    }

    public function testOnlineDesignerSectionListsConfiguredCategories(): void
    {
        $this->module->subSettings['site-category-list'] = [$this->category(['ontology-id' => 'cat1', 'ontology-name' => 'Category One'])];

        $html = $this->module->getOnlineDesignerSection();

        $this->assertStringContainsString("<option value='cat1'>Category One</option>", $html);
    }

    // --- Redirects: refused unless the ontology's "Follow HTTP redirects" is ticked ---

    /** @return array<string, list<mixed>> one ontology's settings as the config dialog submits them */
    private function settingsForCheck(array $overrides = []): array
    {
        $one = array_merge([
            'ontology-id' => 'ont', 'ontology-name' => 'Ontology', 'code-template' => '', 'display-template' => '',
            'return-no-result' => false, 'no-result-label' => '', 'no-result-code' => '',
            'fhir-api-url' => 'http://ts.example.test/fhir', 'authentication-type' => 'none',
            'cc-token-endpoint' => '', 'cc-client-id' => '', 'cc-client-secret' => '',
            'basic-user-id' => '', 'basic-user-password' => '', 'valueset-type' => 'url',
            'valueset' => 'http://example.test/vs', 'priority-codes' => '', 'priority-max-fetch' => '', 'banned-codes' => '',
        ], $overrides);
        return array_map(fn ($value) => [$value], $one);
    }

    public function testByDefaultCurlIsToldNotToFollowRedirects(): void
    {
        FakeHttpTransport::$response = 'ok';

        $this->module->httpGet('https://example.test/fhir/metadata', ['User-Agent: Redcap'], 'https://example.test/fhir');
        $this->module->httpPost('https://example.test/fhir/ValueSet/$expand', '{}', 'application/json', ['User-Agent: Redcap'], 'https://example.test/fhir');

        $this->assertCount(2, FakeHttpTransport::$calls);
        foreach (FakeHttpTransport::$calls as $call) {
            $this->assertFalse($call['follow_location'], $call['method']);
            $this->assertNull($call['max_redirs'], $call['method']);
        }
    }

    public function testByDefaultARedirectIsAFailureAndRecordsWhereItPointed(): void
    {
        FakeHttpTransport::$response = '<html>Moved</html>';
        FakeHttpTransport::$httpCode = 302;
        FakeHttpTransport::$redirectUrl = 'http://user:pw@169.254.169.254/latest/meta-data/';

        $this->assertFalse($this->module->httpGet('https://example.test/fhir/metadata', ['User-Agent: Redcap'], 'https://example.test/fhir'));
        $this->assertSame('http://169.254.169.254/latest/meta-data/', $this->module->getLastRefusedRedirect(), 'credentials stripped');

        FakeHttpTransport::$httpCode = 307;
        $this->assertFalse($this->module->httpPost('https://auth.example.test/token', 'grant_type=client_credentials',
            'application/x-www-form-urlencoded', ['User-Agent: Redcap'], 'https://auth.example.test/token'), 'a token endpoint redirect too');

        FakeHttpTransport::$httpCode = 200;
        $this->assertSame('<html>Moved</html>', $this->module->httpGet('https://example.test/fhir/metadata', ['User-Agent: Redcap'], 'https://example.test/fhir'));
        $this->assertNull($this->module->getLastRefusedRedirect(), 'reset by the next call');

        FakeHttpTransport::$httpCode = 304;
        $this->module->httpGet('https://example.test/fhir/metadata', ['User-Agent: Redcap'], 'https://example.test/fhir');
        $this->assertNull($this->module->getLastRefusedRedirect(), '304 is not a redirect');
    }

    public function testOnlyTheOntologyThatTicksItFollowsRedirects(): void
    {
        $this->module->subSettings['site-category-list'] = [
            $this->category(['ontology-id' => 'follows', 'follow-redirects' => true,
                'authentication-type' => 'cc', 'cc-token-endpoint' => 'https://auth.example.test/token',
                'cc-client-id' => 'id', 'cc-client-secret' => 'secret']),
            $this->category(['ontology-id' => 'refuses']),
        ];
        FakeHttpTransport::$response = json_encode(['access_token' => 'tok-1', 'expires_in' => 3600, 'expansion' => ['contains' => []]]);

        $this->module->searchOntology('follows', 'term', 20);
        $followCount = count(FakeHttpTransport::$calls);
        $this->module->searchOntology('refuses', 'term', 20);
        $followCalls = array_slice(FakeHttpTransport::$calls, 0, $followCount);
        $refuseCalls = array_slice(FakeHttpTransport::$calls, $followCount);

        $this->assertCount(2, $followCalls, 'token POST, then the $expand');
        $this->assertSame('POST', $followCalls[0]['method']);
        foreach ($followCalls as $call) {
            $this->assertTrue($call['follow_location'], $call['method']);
            $this->assertSame(10, $call['max_redirs'], $call['method']);
            $this->assertSame(CURLPROTO_HTTP | CURLPROTO_HTTPS,
                $call['redir_protocols'], $call['method'] . ': http and https only');
        }
        $this->assertSame(CURL_REDIR_POST_301 | CURL_REDIR_POST_302, $followCalls[0]['post_redir'],
            'the token POST keeps its body across a 301 or 302 (a 303 becomes a GET)');
        $this->assertNull($followCalls[1]['post_redir'], 'GET');

        $this->assertCount(1, $refuseCalls);
        $this->assertFalse($refuseCalls[0]['follow_location'], 'the other ontology is unaffected');
    }

    public function testTheSettingsCheckNamesTheOntologyTheRefusedRedirectAndBothFixes(): void
    {
        FakeHttpTransport::$response = '';
        FakeHttpTransport::$httpCode = 301;
        FakeHttpTransport::$redirectUrl = 'https://ts.example.test/fhir/metadata';

        $errors = (string) $this->module->validateSettings($this->settingsForCheck());

        $this->assertStringContainsString("Ontology Id ont - Failed to get metadata for fhir server at 'http://ts.example.test/fhir'", $errors);
        $this->assertStringContainsString("redirected the request to 'https://ts.example.test/fhir',", $errors,
            'the URL to enter: /metadata, which the check added, taken off');
        $this->assertStringContainsString('Enter the URL it redirects to', $errors);
        $this->assertStringContainsString('Follow HTTP redirects from this ontology', $errors);
    }

    public function testTheSettingsCheckReportsARefusedTokenEndpointRedirect(): void
    {
        FakeHttpTransport::$response = '';
        FakeHttpTransport::$httpCode = 307;
        FakeHttpTransport::$redirectUrl = 'https://other.test/token';

        $errors = (string) $this->module->validateSettings($this->settingsForCheck([
            'authentication-type' => 'cc', 'cc-token-endpoint' => 'https://auth.example.test/token',
            'cc-client-id' => 'id', 'cc-client-secret' => 'secret',
        ]));

        $this->assertStringContainsString(
            "Failed to get Authentication Token for fhir server at 'https://auth.example.test/token' - the server redirected the request to 'https://other.test/token'",
            $errors);
    }

    public function testTheSettingsCheckEscapesTheRedirectTargetAndTheConfiguredUrls(): void
    {
        FakeHttpTransport::$response = '';
        FakeHttpTransport::$httpCode = 302;
        FakeHttpTransport::$redirectUrl = 'https://evil.test/"><script>alert(1)</script>';

        $errors = (string) $this->module->validateSettings($this->settingsForCheck([
            'fhir-api-url' => 'https://ts.example.test/fhir"><img src=x onerror=alert(1)>',
            'authentication-type' => 'cc', 'cc-token-endpoint' => 'https://auth.example.test/token"><b>',
            'cc-client-id' => 'id', 'cc-client-secret' => 'secret',
        ]));

        $this->assertStringContainsString('Failed to get metadata', $errors);
        $this->assertStringContainsString('Failed to get Authentication Token', $errors);
        $this->assertStringContainsString('&lt;script&gt;', $errors);
        foreach (['<script>', '<img', '<b>'] as $markup) {
            $this->assertStringNotContainsString($markup, $errors);
        }
    }

    public function testTheSettingsCheckUsesTheSubmittedSettingNotTheStoredOne(): void
    {
        // (stored: not ticked; the admin ticks it in this save)
        FakeHttpTransport::$response = '{"resourceType":"CapabilityStatement"}';

        $errors = (string) $this->module->validateSettings($this->settingsForCheck(['follow-redirects' => true]));

        $this->assertStringNotContainsString('redirect', $errors);
        $this->assertTrue(FakeHttpTransport::$calls[0]['follow_location']);

        // ...and the other way round: stored ticked, unticked in this save
        FakeHttpTransport::reset();
        $this->module->subSettings['site-category-list'] = [$this->category(['ontology-id' => 'ont', 'follow-redirects' => true])];
        FakeHttpTransport::$response = '';
        FakeHttpTransport::$httpCode = 302;
        FakeHttpTransport::$redirectUrl = 'https://ts.example.test/fhir/metadata';
        $errors = (string) $this->module->validateSettings($this->settingsForCheck(['follow-redirects' => false]));
        $this->assertFalse(FakeHttpTransport::$calls[0]['follow_location']);
        $this->assertStringContainsString('redirected the request to', $errors);
    }

    public function testTheSettingsCheckDoesNotSayTickTheSettingWhenTheFallbackRefused(): void
    {
        // (curl can't complete the request; the file_get_contents fallback, which never follows, gets a 302)
        $module = new class extends AdvancedFhirOntologyExternalModule {
            #[\Override]
            public function httpGet($fullUrl, $headers, $base, $followRedirects = false, $skipTls = false)
            {
                $refuse = new \ReflectionMethod(AdvancedFhirOntologyExternalModule::class, 'refuseRedirect');
                $refuse->invoke($this, $fullUrl, 'https://ts.example.test/fhir/metadata', 'test', true);
                return false;
            }
        };

        $errors = (string) $module->validateSettings($this->settingsForCheck(['follow-redirects' => true]));

        $this->assertStringContainsString("redirected the request to 'https://ts.example.test/fhir'", $errors);
        $this->assertStringContainsString("curl extension is unavailable or can't complete the request", $errors);
        $this->assertStringNotContainsString('tick', $errors);
    }

    public function testTheSettingsCheckSuggestsTheTargetWithoutItsQueryString(): void
    {
        FakeHttpTransport::$response = '';
        FakeHttpTransport::$httpCode = 302;
        FakeHttpTransport::$redirectUrl = 'https://ts.example.test/fhir/metadata?_format=json';

        $errors = (string) $this->module->validateSettings($this->settingsForCheck());

        $this->assertStringContainsString("redirected the request to 'https://ts.example.test/fhir',", $errors);
    }

    public function testARelativeLocationIsReportedAsAFullUrl(): void
    {
        $module = new class extends AdvancedFhirOntologyExternalModule {
            #[\Override]
            public function httpGet($fullUrl, $headers, $base, $followRedirects = false, $skipTls = false)
            {
                $refuse = new \ReflectionMethod(AdvancedFhirOntologyExternalModule::class, 'refuseRedirect');
                $refuse->invoke($this, $fullUrl, '/r4/metadata', 'test', true);
                return false;
            }
        };

        $errors = (string) $module->validateSettings($this->settingsForCheck());

        $this->assertStringContainsString("redirected the request to 'http://ts.example.test/r4'", $errors);
    }

    public function testARedirectChainCurlCannotFinishIsReportedWhenFollowing(): void
    {
        // (following, but curl ends on a redirect: too many, a non-http(s) Location, or an unreachable target)
        FakeHttpTransport::$response = false;
        FakeHttpTransport::$httpCode = 302;

        $errors = (string) $this->module->validateSettings($this->settingsForCheck(['follow-redirects' => true]));

        $this->assertStringContainsString("redirects could not be followed to the end", $errors);
        $this->assertStringNotContainsString('tick', $errors);
    }

    public function testTheSettingsCheckEscapesTheValuesItReportsAsIllegal(): void
    {
        FakeHttpTransport::$response = '{"resourceType":"CapabilityStatement"}';

        $errors = (string) $this->module->validateSettings($this->settingsForCheck([
            'ontology-id' => 'x<b>', 'ontology-name' => '<img src=x onerror=alert(1)>',
            'code-template' => '<i>${CODE}', 'display-template' => '<u>', 'priority-max-fetch' => '<s>',
        ]));

        $this->assertStringContainsString('has illegal characters', $errors);
        $this->assertStringContainsString('Priority Max Fetch should be an integer - &lt;s&gt;', $errors);
        foreach (['<b>', '<img', '<i>', '<u>', '<s>'] as $markup) {
            $this->assertStringNotContainsString($markup, $errors);
        }
    }

    public function testPriorityMaxFetchAcceptsAnIntegerAndReportsAnythingElse(): void
    {
        // (the check was inverted from the first commit: a number couldn't be saved, and anything else could)
        FakeHttpTransport::$response = '{"resourceType":"CapabilityStatement"}';

        $this->assertStringNotContainsString('Priority Max Fetch',
            (string) $this->module->validateSettings($this->settingsForCheck(['priority-max-fetch' => '5'])));
        $this->assertStringContainsString('Priority Max Fetch should be an integer',
            (string) $this->module->validateSettings($this->settingsForCheck(['priority-max-fetch' => 'abc'])));
        $this->assertStringNotContainsString('Priority Max Fetch',
            (string) $this->module->validateSettings($this->settingsForCheck(['priority-max-fetch' => ''])), 'blank is allowed');
    }

    public function testTheSettingsCheckEscapesADuplicatedName(): void
    {
        FakeHttpTransport::$response = '{"resourceType":"CapabilityStatement"}';
        $settings = $this->settingsForCheck(['ontology-name' => 'A & B "x"']);
        foreach ($settings as $key => $values) {
            $settings[$key][] = $key === 'ontology-id' ? 'ont2' : $values[0];
        }

        $errors = (string) $this->module->validateSettings($settings);

        // (REDCap shows it in a plain-text alert: only < and > are escaped)
        $this->assertStringContainsString('Ontology name is a duplicate - A & B "x"', $errors);
    }

    // --- TLS certificate checks, refusals, timeouts, tokens ---

    /** A module whose fallback requests are recorded, not made. */
    private function moduleWithFakeFallback(): AdvancedFhirOntologyExternalModule
    {
        return new class extends AdvancedFhirOntologyExternalModule {
            /** @var list<array{url: string, context: array<string, array<string, mixed>>}> */
            public array $streamRequests = [];

            /** @var array{0: string|false, 1: list<string>, 2: list<string>} */
            public array $streamResponse = [false, [], []];

            #[\Override]
            protected function streamRequest(string $fullUrl, array $context): array
            {
                $this->streamRequests[] = ['url' => $fullUrl, 'context' => $context];
                return $this->streamResponse;
            }

            /** @return array{0: string|false, 1: list<string>, 2: list<string>} */
            public function realStreamRequest(string $fullUrl): array
            {
                return parent::streamRequest($fullUrl, ['http' => ['timeout' => 1]]);
            }
        };
    }

    public function testByDefaultCurlChecksTheCertificateAndHostName(): void
    {
        FakeHttpTransport::$response = 'ok';

        $this->module->httpGet('https://example.test/fhir/metadata', ['User-Agent: Redcap'], 'https://example.test/fhir');
        $this->module->httpPost('https://example.test/fhir/ValueSet/$expand', '{}', 'application/json', ['User-Agent: Redcap'], 'https://example.test/fhir');

        $this->assertCount(2, FakeHttpTransport::$calls);
        foreach (FakeHttpTransport::$calls as $call) {
            $this->assertTrue($call['verify_peer'], $call['method']);
            $this->assertSame(2, $call['verify_host'], $call['method']);
        }
    }

    public function testOnlyTheOntologyThatTicksSkipGoesWithoutCertificateChecks(): void
    {
        $this->module->subSettings['site-category-list'] = [
            $this->category(['ontology-id' => 'skips', 'skip-tls-verify' => true,
                'authentication-type' => 'cc', 'cc-token-endpoint' => 'https://auth.example.test/token',
                'cc-client-id' => 'id', 'cc-client-secret' => 'secret']),
            $this->category(['ontology-id' => 'checks', 'skip-tls-verify' => 'false']),
        ];
        FakeHttpTransport::$response = json_encode(['access_token' => 'tok-1', 'expires_in' => 3600, 'expansion' => ['contains' => []]]);

        $this->module->searchOntology('skips', 'term', 20);
        $this->module->searchOntology('checks', 'term', 20);

        $this->assertCount(3, FakeHttpTransport::$calls, 'token POST and $expand, then the other $expand');
        foreach ([0, 1] as $i) {
            $this->assertFalse(FakeHttpTransport::$calls[$i]['verify_peer'], (string) $i);
            $this->assertSame(0, FakeHttpTransport::$calls[$i]['verify_host'], (string) $i);
        }
        $this->assertTrue(FakeHttpTransport::$calls[2]['verify_peer'], 'the other ontology (a stored "false" too)');
    }

    public function testTheFallbackChecksTheCertificateUnlessSkipped(): void
    {
        $module = $this->moduleWithFakeFallback();
        FakeHttpTransport::$httpCode = 0;
        $module->streamResponse = ['ok', ['HTTP/1.1 200 OK'], []];

        $this->assertSame('ok', $module->httpGet('https://example.test/fhir/metadata', ['User-Agent: Redcap'], 'https://example.test/fhir'));
        $this->assertSame(['verify_peer' => true, 'verify_peer_name' => true], $module->streamRequests[0]['context']['ssl']);
        $this->assertSame(0, $module->streamRequests[0]['context']['http']['follow_location']);

        $module->httpPost('https://example.test/fhir/ValueSet/$expand', '{}', 'application/json', ['User-Agent: Redcap'], 'https://example.test/fhir', false, true);
        $this->assertSame(['verify_peer' => false, 'verify_peer_name' => false], $module->streamRequests[1]['context']['ssl']);
    }

    public function testACertificateFailureIsNotRetriedOnTheFallbackAndTheSettingsCheckExplainsIt(): void
    {
        $module = $this->moduleWithFakeFallback();
        FakeHttpTransport::$httpCode = 0;
        FakeHttpTransport::$errno = 60;

        $errors = (string) $module->validateSettings($this->settingsForCheck(['fhir-api-url' => 'https://ts.example.test/fhir']));

        $this->assertSame([], $module->streamRequests, 'not sent again on the fallback');
        $this->assertStringContainsString("Ontology Id ont - Failed to get metadata for fhir server at 'https://ts.example.test/fhir' - the"
            . " server's TLS certificate could not be verified", $errors);
        $this->assertStringContainsString("PHP's CA bundle", $errors);
        $this->assertStringContainsString("Skip TLS certificate checks for this ontology's FHIR server and token endpoint", $errors);
    }

    public function testTheSettingsCheckUsesTheSubmittedSkipSetting(): void
    {
        FakeHttpTransport::$response = '{}';

        $this->module->validateSettings($this->settingsForCheck(['skip-tls-verify' => true]));
        $this->assertFalse(FakeHttpTransport::$calls[0]['verify_peer']);

        FakeHttpTransport::reset();
        FakeHttpTransport::$response = '{}';
        $this->module->validateSettings($this->settingsForCheck());
        $this->assertTrue(FakeHttpTransport::$calls[0]['verify_peer']);
    }

    public function testAFallbackCertificateFailureIsRecognised(): void
    {
        $module = $this->moduleWithFakeFallback();
        FakeHttpTransport::$httpCode = 0;
        // (the warnings PHP 8.3 gives for a self-signed certificate: the last one doesn't name it)
        $module->streamResponse = [false, [], [
            "file_get_contents(): SSL operation failed with code 1. OpenSSL Error messages:\nerror:0A000086:SSL routines::certificate verify failed",
            'file_get_contents(): Failed to enable crypto',
            'file_get_contents(https://ts.example.test/fhir/metadata): Failed to open stream: operation failed',
        ]];

        $errors = (string) $module->validateSettings($this->settingsForCheck(['fhir-api-url' => 'https://ts.example.test/fhir']));

        $this->assertStringContainsString("the server's TLS certificate could not be verified", $errors);
    }

    public function testTheFallbackCollectsEveryWarningAndLeavesTheErrorHandlerAsItWas(): void
    {
        $module = $this->moduleWithFakeFallback();
        $before = set_error_handler(null);
        restore_error_handler();

        [$content, , $warnings] = $module->realStreamRequest('file:///nonexistent/advanced-fhir-test');

        $this->assertFalse($content);
        $this->assertNotEmpty($warnings);
        $this->assertStringContainsString('Failed to open stream', end($warnings));
        $after = set_error_handler(null);
        restore_error_handler();
        $this->assertSame($before, $after);
    }

    public function testARefusalIsAFailureNamedByTheSettingsCheck(): void
    {
        FakeHttpTransport::$response = '{"resourceType":"OperationOutcome"}';
        FakeHttpTransport::$httpCode = 401;

        $errors = (string) $this->module->validateSettings($this->settingsForCheck());

        $this->assertStringContainsString("Failed to get metadata for fhir server at 'http://ts.example.test/fhir' - the server answered"
            . ' HTTP 401 (check the authentication settings)', $errors);
    }

    public function testEveryStatusFrom400IsAFailure(): void
    {
        FakeHttpTransport::$response = '{"resourceType":"OperationOutcome"}';
        foreach ([400, 401, 403, 404, 407, 410, 422, 500, 503] as $status) {
            FakeHttpTransport::$httpCode = $status;
            $this->assertFalse($this->module->httpGet('https://example.test/fhir/metadata', [], 'https://example.test/fhir'), (string) $status);
        }
        FakeHttpTransport::$httpCode = 299;
        $this->assertSame('{"resourceType":"OperationOutcome"}', $this->module->httpGet('https://example.test/fhir/metadata', [], 'https://example.test/fhir'));
    }

    public function testARefusedLookupIsNotReadAsAnEmptyResult(): void
    {
        $this->module->subSettings['site-category-list'] = [$this->category(['return-no-result' => true,
            'no-result-label' => 'Nothing found', 'no-result-code' => 'NONE'])];
        FakeHttpTransport::$response = '{"resourceType":"OperationOutcome"}';
        FakeHttpTransport::$httpCode = 403;

        $this->assertSame([], $this->module->searchOntology('test-cat', 'term', 20));
    }

    public function testAFallbackRefusalIsRecorded(): void
    {
        $module = $this->moduleWithFakeFallback();
        FakeHttpTransport::$httpCode = 0;
        $module->streamResponse = [false, ['HTTP/1.1 401 Unauthorized', 'WWW-Authenticate: Bearer'], []];

        $errors = (string) $module->validateSettings($this->settingsForCheck());

        $this->assertStringContainsString('the server answered HTTP 401', $errors);
    }

    public function testARequestThatRunsOutOfTimeIsNotSentAgainOnTheFallback(): void
    {
        $module = $this->moduleWithFakeFallback();
        FakeHttpTransport::$httpCode = 0;
        FakeHttpTransport::$errno = CURLE_OPERATION_TIMEDOUT;

        $this->assertFalse($module->httpGet('https://example.test/fhir/metadata', [], 'https://example.test/fhir'));
        $this->assertFalse($module->httpPost('https://example.test/token', 'grant_type=client_credentials',
            'application/x-www-form-urlencoded', [], 'https://example.test/token'));
        $this->assertSame([], $module->streamRequests);
    }

    public function testWhenCurlCannotConnectTheFallbackIsStillTried(): void
    {
        $module = $this->moduleWithFakeFallback();
        FakeHttpTransport::$httpCode = 0;
        FakeHttpTransport::$errno = 7;
        $module->streamResponse = ['ok', ['HTTP/1.1 200 OK'], []];

        $this->assertSame('ok', $module->httpGet('https://example.test/fhir/metadata', [], 'https://example.test/fhir'));
        $this->assertCount(1, $module->streamRequests);
    }

    public function testARedirectChainThatStopsPartWayIsUnfinishedNotAFallbackRefusal(): void
    {
        $module = $this->moduleWithFakeFallback();
        FakeHttpTransport::$httpCode = 0;
        FakeHttpTransport::$errno = 7;
        FakeHttpTransport::$redirectCount = 1;
        $module->streamResponse = ['', ['HTTP/1.1 302 Found', 'Location: https://down.test/fhir/metadata'], []];

        $errors = (string) $module->validateSettings($this->settingsForCheck(['follow-redirects' => true]));

        $this->assertSame([], $module->streamRequests);
        $this->assertStringContainsString('could not be followed to the end', $errors);
    }

    public function testATokenRequestIsAPostThatA303TurnsIntoAGet(): void
    {
        FakeHttpTransport::$response = 'ok';

        $this->module->httpPost('https://example.test/token', 'grant_type=client_credentials', 'application/x-www-form-urlencoded', [], 'https://example.test/token');

        $this->assertTrue(FakeHttpTransport::$calls[0]['post']);
        $this->assertNull(FakeHttpTransport::$calls[0]['custom_request'], 'a custom POST method would stay POST after a 303');
    }

    public function testNoLookupIsSentWithoutTheTokenItNeeds(): void
    {
        $this->module->subSettings['site-category-list'] = [$this->category([
            'authentication-type' => 'cc', 'cc-token-endpoint' => 'https://auth.example.test/token',
            'cc-client-id' => 'id', 'cc-client-secret' => 'secret',
            'return-no-result' => true, 'no-result-label' => 'Nothing found', 'no-result-code' => 'NONE'])];
        FakeHttpTransport::$response = false;

        $this->assertSame([], $this->module->searchOntology('test-cat', 'term', 20), 'a failure, not "Nothing found"');

        $this->assertCount(1, FakeHttpTransport::$calls);
        $this->assertSame('https://auth.example.test/token', FakeHttpTransport::$calls[0]['url'], 'only the token request');
        $this->assertFalse($this->module->isCircuitOpen('test-cat'));
        $this->assertEmpty(array_filter($this->module->systemSettings, fn ($v, $k) => strpos((string) $k, 'breaker') !== false && $v,
            ARRAY_FILTER_USE_BOTH), 'not the FHIR server\'s failure');
    }

    public function testSettingsCheckErrorsShowAUrlsAmpersandsAsTheyAre(): void
    {
        FakeHttpTransport::$response = false;

        $errors = (string) $this->module->validateSettings($this->settingsForCheck([
            'authentication-type' => 'cc', 'cc-token-endpoint' => "https://auth.example.test/token?realm=a&x=o'b",
            'cc-client-id' => 'id', 'cc-client-secret' => 'secret',
        ]));

        $this->assertStringContainsString("https://auth.example.test/token?realm=a&x=o'b", $errors, 'a plain-text alert');
    }

    public function testEachRequestStartsWithoutTheLastOnesFailure(): void
    {
        FakeHttpTransport::$response = '';
        FakeHttpTransport::$httpCode = 401;
        $this->module->validateSettings($this->settingsForCheck());

        FakeHttpTransport::$httpCode = 302;
        FakeHttpTransport::$redirectUrl = 'https://ts.example.test/fhir/metadata';
        $errors = (string) $this->module->validateSettings($this->settingsForCheck());

        $this->assertStringContainsString('redirected the request', $errors);
        $this->assertStringNotContainsString('HTTP 401', $errors);
    }

    // --- review fixes ---

    public function testWithClientCredentialsTheMetadataProbeGoesWithTheToken(): void
    {
        FakeHttpTransport::$response = json_encode(['access_token' => 'tok-1', 'expires_in' => 3600, 'resourceType' => 'CapabilityStatement']);

        $errors = (string) $this->module->validateSettings($this->settingsForCheck([
            'authentication-type' => 'cc', 'cc-token-endpoint' => 'https://auth.example.test/token',
            'cc-client-id' => 'id', 'cc-client-secret' => 'secret',
        ]));

        $this->assertStringNotContainsString('Failed', $errors);
        $this->assertSame('https://auth.example.test/token', FakeHttpTransport::$calls[0]['url'], 'the token first');
        $this->assertSame('http://ts.example.test/fhir/metadata', FakeHttpTransport::$calls[1]['url']);
        $this->assertContains('Authorization: Bearer tok-1', FakeHttpTransport::$calls[1]['headers']);
        $this->assertNotContains('Authorization: Basic ' . base64_encode('id:secret'), FakeHttpTransport::$calls[1]['headers'],
            'the client secret only goes to the token endpoint');
    }

    public function testTheMetadataErrorStillComesFirst(): void
    {
        FakeHttpTransport::$response = false;
        FakeHttpTransport::$httpCode = 503;

        $errors = (string) $this->module->validateSettings($this->settingsForCheck([
            'authentication-type' => 'cc', 'cc-token-endpoint' => 'https://auth.example.test/token',
            'cc-client-id' => 'id', 'cc-client-secret' => 'secret',
        ]));

        $metadataAt = strpos($errors, 'Ontology Id ont - Failed to get metadata');
        $tokenAt = strpos($errors, 'Failed to get Authentication Token');
        $this->assertNotFalse($metadataAt);
        $this->assertNotFalse($tokenAt);
        $this->assertLessThan($tokenAt, $metadataAt);
    }

    public function testTheLogLeavesOutTheQueryAUserTyped(): void
    {
        $log = (string) tempnam(sys_get_temp_dir(), 'fhirlog');
        $previous = (string) ini_get('error_log');
        ini_set('error_log', $log);
        try {
            FakeHttpTransport::$response = '{}';
            FakeHttpTransport::$httpCode = 404;
            $this->module->httpGet('https://example.test/fhir/ValueSet/$expand?url=x&filter=asthma', [], 'https://example.test/fhir');
            FakeHttpTransport::$httpCode = 0;
            FakeHttpTransport::$errno = CURLE_OPERATION_TIMEDOUT;
            $this->module->httpGet('https://example.test/fhir/ValueSet/$expand?url=x&filter=asthma', [], 'https://example.test/fhir');
            FakeHttpTransport::$errno = 60;
            $this->module->httpGet('https://example.test/fhir/ValueSet/$expand?url=x&filter=asthma', [], 'https://example.test/fhir');
            $logged = (string) file_get_contents($log);
        } finally {
            ini_set('error_log', $previous);
            @unlink($log);
        }
        $this->assertSame(3, substr_count($logged, 'https://example.test/fhir/ValueSet/$expand'));
        $this->assertStringNotContainsString('asthma', $logged);
    }

    public function testAMissingCaBundleIsNotBlamedOnTheServer(): void
    {
        FakeHttpTransport::$httpCode = 0;
        FakeHttpTransport::$errno = 77;

        $errors = (string) $this->module->validateSettings($this->settingsForCheck());

        $this->assertStringContainsString("PHP's CA bundle on the REDCap server could not be loaded", $errors);
        $this->assertStringNotContainsString('Skip TLS', $errors, 'turning checks off is not the fix');
    }

    private function captureLog(callable $run): string
    {
        $log = (string) tempnam(sys_get_temp_dir(), 'fhirlog');
        $previous = (string) ini_get('error_log');
        ini_set('error_log', $log);
        try {
            $run();
            return (string) file_get_contents($log);
        } finally {
            ini_set('error_log', $previous);
            @unlink($log);
        }
    }

    public function testATokenEndpointsOauthErrorIsShownAndLogged(): void
    {
        FakeHttpTransport::$response = '{"error":"invalid_client","error_description":"Client <b>authentication</b> failed"}';
        FakeHttpTransport::$httpCode = 401;
        $settings = $this->settingsForCheck(['authentication-type' => 'cc', 'cc-token-endpoint' => 'https://auth.example.test/token',
            'cc-client-id' => 'id', 'cc-client-secret' => 'secret']);

        $errors = (string) $this->module->validateSettings($settings);
        $this->assertStringContainsString("Failed to get Authentication Token for fhir server at 'https://auth.example.test/token' - the server"
            . ' answered HTTP 401 (check the authentication settings): invalid_client - Client &lt;b&gt;authentication&lt;/b&gt; failed', $errors);

        $this->module->subSettings['site-category-list'] = [$this->category(['authentication-type' => 'cc',
            'cc-token-endpoint' => 'https://auth.example.test/token', 'cc-client-id' => 'id', 'cc-client-secret' => 'secret'])];
        $logged = $this->captureLog(fn () => $this->module->searchOntology('test-cat', 'term', 20));
        $this->assertStringContainsString('Failed to negotiate auth token : https://auth.example.test/token answered HTTP 401: "invalid_client - Client <b>authentication</b> failed"', $logged);
    }

    public function testWhenTheTokenFailsTheProbesRefusalIsNotASecondError(): void
    {
        FakeHttpTransport::$response = '{"error":"invalid_client"}';
        FakeHttpTransport::$httpCode = 401;

        $errors = (string) $this->module->validateSettings($this->settingsForCheck(['authentication-type' => 'cc',
            'cc-token-endpoint' => 'https://auth.example.test/token', 'cc-client-id' => 'id', 'cc-client-secret' => 'secret']));

        $this->assertStringContainsString('Failed to get Authentication Token', $errors);
        $this->assertStringNotContainsString('Failed to get metadata', $errors);
    }

    public function testARedirectTargetsQueryIsNotLogged(): void
    {
        FakeHttpTransport::$response = '';
        FakeHttpTransport::$httpCode = 301;
        FakeHttpTransport::$redirectUrl = 'https://other.example.test/fhir/ValueSet/$expand?url=x&filter=asthma';

        $logged = $this->captureLog(fn () => $this->module->httpGet('https://example.test/fhir/ValueSet/$expand?url=x&filter=asthma', [], 'https://example.test/fhir'));

        $this->assertStringContainsString('"https://other.example.test/fhir/ValueSet/$expand"', $logged);
        $this->assertStringNotContainsString('asthma', $logged);
    }

    public function testATimeoutIsNamedByTheSettingsCheck(): void
    {
        FakeHttpTransport::$httpCode = 0;
        FakeHttpTransport::$errno = CURLE_OPERATION_TIMEDOUT;

        $errors = (string) $this->module->validateSettings($this->settingsForCheck());

        $this->assertStringContainsString('Failed to get metadata for fhir server at \'http://ts.example.test/fhir\' - no answer within 10 seconds', $errors);
    }

    public function testACertificateFailureAfterARedirectNamesTheRedirect(): void
    {
        FakeHttpTransport::$httpCode = 0;
        FakeHttpTransport::$errno = 60;
        FakeHttpTransport::$redirectCount = 1;

        $errors = (string) $this->module->validateSettings($this->settingsForCheck(['follow-redirects' => true]));

        $this->assertStringContainsString('the TLS certificate of the server it led to could not be verified', $errors);
        $this->assertStringNotContainsString('Skip TLS', $errors);
    }

    public function testAProxyRefusalNamesTheProxy(): void
    {
        FakeHttpTransport::$response = '';
        FakeHttpTransport::$httpCode = 407;

        $errors = (string) $this->module->validateSettings($this->settingsForCheck());

        $this->assertStringContainsString('the proxy refused the request (HTTP 407)', $errors);
    }

    public function testATimeoutDoesNotOutliveItsRequest(): void
    {
        FakeHttpTransport::$httpCode = 0;
        FakeHttpTransport::$errno = CURLE_OPERATION_TIMEDOUT;
        $this->module->validateSettings($this->settingsForCheck());

        FakeHttpTransport::$errno = 0;
        FakeHttpTransport::$response = '';
        FakeHttpTransport::$httpCode = 302;
        FakeHttpTransport::$redirectUrl = 'https://ts.example.test/fhir/metadata';
        $errors = (string) $this->module->validateSettings($this->settingsForCheck());

        $this->assertStringContainsString('redirected the request', $errors);
        $this->assertStringNotContainsString('no answer within', $errors);
    }

    public function testATokenEndpointCannotForgeALogLine(): void
    {
        $this->module->subSettings['site-category-list'] = [$this->category(['authentication-type' => 'cc', 'cc-token-endpoint' => 'https://auth.example.test/token', 'cc-client-id' => 'id', 'cc-client-secret' => 'secret'])];
        FakeHttpTransport::$response = '{"error":"x\\nForged: line"}';
        FakeHttpTransport::$httpCode = 400;

        $logged = $this->captureLog(fn () => $this->module->searchOntology('test-cat', 'term', 20));

        $this->assertStringContainsString('answered HTTP 400: "x\\nForged: line"', $logged);
        $this->assertStringNotContainsString("\nForged", $logged);
    }

    public function testAnOauthErrorOn400StillPointsAtTheAuthenticationSettings(): void
    {
        FakeHttpTransport::$response = '{"error":"unauthorized_client"}';
        FakeHttpTransport::$httpCode = 400;

        $errors = (string) $this->module->validateSettings($this->settingsForCheck(['authentication-type' => 'cc', 'cc-token-endpoint' => 'https://auth.example.test/token', 'cc-client-id' => 'id', 'cc-client-secret' => 'secret']));

        $this->assertStringContainsString('answered HTTP 400 (check the authentication settings): unauthorized_client', $errors);
    }

    public function testAProxyRefusingAnHttpsConnectIsNamedAndNotRetriedOnTheFallback(): void
    {
        FakeHttpTransport::$httpCode = 0;
        FakeHttpTransport::$errno = 56;
        FakeHttpTransport::$connectCode = 407;

        $errors = (string) $this->module->validateSettings($this->settingsForCheck());

        $this->assertStringContainsString('the proxy refused the request (HTTP 407)', $errors);
    }

    // --- a refused cached token, a hanging token endpoint, the fallback's refusals ---

    private const VS_BODY = '{"resourceType":"ValueSet","expansion":{"contains":[{"code":"1","system":"http://s","display":"One"}]}}';

    /**
     * A client-credentials ontology, and $cached (if any) in the session as its token still within
     * its expiry - one the server has accepted before, unless $accepted is false.
     */
    private function withClientCredentials(?string $cached, bool $accepted = true): void
    {
        $this->module->subSettings['site-category-list'] = [$this->category(['authentication-type' => 'cc',
            'cc-token-endpoint' => 'https://auth.example.test/token', 'cc-client-id' => 'id', 'cc-client-secret' => 'secret'])];
        if ($cached !== null) {
            $suffix = hash('sha256', "https://auth.example.test/token\0id\0secret");
            $_SESSION['ADVFHIR_' . $suffix . '_TOKEN'] = $cached;
            $_SESSION['ADVFHIR_' . $suffix . '_TOKEN_EXPIRES'] = time() + 600;
            if ($accepted) {
                $_SESSION['ADVFHIR_' . $suffix . '_TOKEN_ACCEPTED'] = $cached;
            }
        }
    }

    private function cachedToken(): ?string
    {
        return $_SESSION['ADVFHIR_' . hash('sha256', "https://auth.example.test/token\0id\0secret") . '_TOKEN'] ?? null;
    }

    /** @return list<string> each request as "METHOD bearer-token-or-dash" */
    private function requestsSent(): array
    {
        return array_map(static function (array $call): string {
            $bearer = '-';
            foreach ($call['headers'] as $header) {
                if (str_starts_with($header, 'Authorization: Bearer ')) {
                    $bearer = substr($header, 22);
                }
            }
            return $call['method'] . ' ' . $bearer;
        }, FakeHttpTransport::$calls);
    }

    public function testARefusedCachedTokenIsReplacedAndTheSearchSentOnceMore(): void
    {
        $this->withClientCredentials('old');
        FakeHttpTransport::$queue = [['{}', 401], ['{"access_token":"new","expires_in":3600}', 200], [self::VS_BODY, 200]];

        $results = $this->module->searchOntology('test-cat', 'one', 20);

        $this->assertSame(['1' => 'One'], $results);
        $this->assertSame(['GET old', 'POST -', 'GET new'], $this->requestsSent());
        $this->assertSame('new', $this->cachedToken());
    }

    public function testAFreshTokenThatIsRefusedIsNotRetried(): void
    {
        $this->withClientCredentials(null);
        FakeHttpTransport::$queue = [['{"access_token":"new"}', 200], ['{}', 401]];

        $this->module->searchOntology('test-cat', 'one', 20);

        $this->assertSame(['POST -', 'GET new'], $this->requestsSent());
    }

    public function testAnEarlierCachedTokenDoesNotMakeALaterFreshOneRetry(): void
    {
        $this->withClientCredentials('old');
        FakeHttpTransport::$queue = [[self::VS_BODY, 200]];
        $this->module->searchOntology('test-cat', 'one', 20);

        $_SESSION['ADVFHIR_' . hash('sha256', "https://auth.example.test/token\0id\0secret") . '_TOKEN_EXPIRES'] = time() - 1;
        FakeHttpTransport::$calls = [];
        FakeHttpTransport::$queue = [['{"access_token":"new"}', 200], ['{}', 401]];
        $this->module->searchOntology('test-cat', 'two', 20);

        $this->assertSame(['POST -', 'GET new'], $this->requestsSent());
    }

    public function testA403IsNotRetriedAndKeepsTheCachedToken(): void
    {
        $this->withClientCredentials('old');
        FakeHttpTransport::$queue = [['{}', 403]];

        $this->module->searchOntology('test-cat', 'one', 20);

        $this->assertSame(['GET old'], $this->requestsSent());
        $this->assertSame('old', $this->cachedToken());
    }

    public function testNoSecondSearchWhenTheNewTokenCannotBeFetched(): void
    {
        $this->withClientCredentials('old');
        FakeHttpTransport::$queue = [['{}', 401], ['{"error":"invalid_client"}', 401]];

        $this->module->searchOntology('test-cat', 'one', 20);

        $this->assertSame(['GET old', 'POST -'], $this->requestsSent());
        $this->assertNull($this->cachedToken());
    }

    public function testASearchSendsAtMostTwoRequests(): void
    {
        $this->withClientCredentials('old');
        FakeHttpTransport::$queue = [['{}', 401], ['{"access_token":"new"}', 200], ['{}', 401], ['{"access_token":"newer"}', 200]];

        $this->module->searchOntology('test-cat', 'one', 20);

        $this->assertSame(['GET old', 'POST -', 'GET new'], $this->requestsSent());
    }

    public function testASuccessfulRetryClearsTheBreakersCount(): void
    {
        $this->withClientCredentials('old');
        $this->module->systemSettings['fhir_breaker_failures_test-cat'] = 2;
        FakeHttpTransport::$queue = [['{}', 401], ['{"access_token":"new"}', 200], [self::VS_BODY, 200]];

        $this->module->searchOntology('test-cat', 'one', 20);

        $this->assertSame(0, (int) $this->module->systemSettings['fhir_breaker_failures_test-cat']);
    }

    public function testATokenEndpointThatHangsCountsForTheBreaker(): void
    {
        $this->withClientCredentials(null);
        $this->module->systemSettings['fhir-timeout'] = 1;
        FakeHttpTransport::$httpCode = 0;
        FakeHttpTransport::$errno = CURLE_OPERATION_TIMEDOUT;
        FakeHttpTransport::$delay = 0.85;

        $this->module->searchOntology('test-cat', 'one', 20);

        $this->assertSame(1, (int) $this->module->systemSettings['fhir_breaker_failures_test-cat']);
        $this->assertSame(['POST -'], $this->requestsSent());
    }

    public function testATokenRefusedAtOnceIsNotCountedForTheBreaker(): void
    {
        $this->withClientCredentials(null);
        FakeHttpTransport::$queue = [['{"error":"invalid_client"}', 401]];

        $this->module->searchOntology('test-cat', 'one', 20);

        $this->assertSame(0, (int) ($this->module->systemSettings['fhir_breaker_failures_test-cat'] ?? 0));
    }

    public function testAnOpenBreakerSendsNoTokenRequest(): void
    {
        $this->withClientCredentials(null);
        $this->module->systemSettings['fhir_breaker_open_until_test-cat'] = time() + 60;

        $this->module->searchOntology('test-cat', 'one', 20);

        $this->assertSame([], $this->requestsSent());
    }

    public function testTheFallbackKeepsARefusalsBodyForTheSettingsCheck(): void
    {
        $module = $this->moduleWithFakeFallback();
        FakeHttpTransport::$httpCode = 0;
        $module->streamResponse = ['{"error":"invalid_client","error_description":"Bad secret"}', ['HTTP/1.1 401 Unauthorized'], []];

        $errors = (string) $module->validateSettings($this->settingsForCheck(['authentication-type' => 'cc',
            'cc-token-endpoint' => 'https://auth.example.test/token', 'cc-client-id' => 'id', 'cc-client-secret' => 'secret']));

        $this->assertTrue($module->streamRequests[0]['context']['http']['ignore_errors']);
        $this->assertStringContainsString('answered HTTP 401 (check the authentication settings): invalid_client - Bad secret', $errors);
    }

    public function testTheFallbackNeverReturnsARefusalsBodyAsAResult(): void
    {
        $module = $this->moduleWithFakeFallback();
        FakeHttpTransport::$httpCode = 0;
        $module->streamResponse = ['<html>Service Unavailable</html>', ['HTTP/1.1 503 Service Unavailable'], []];

        $this->assertFalse($module->httpGet('https://example.test/fhir/metadata', ['User-Agent: Redcap'], 'https://example.test/fhir'));
        $this->assertFalse($module->httpPost('https://example.test/fhir/ValueSet/$expand', '{}', 'application/json', ['User-Agent: Redcap'], 'https://example.test/fhir'));
    }

    public function testAnEmptyTokenEndpointIsNamedAndNothingIsSentToIt(): void
    {
        FakeHttpTransport::$response = '{}';

        $errors = (string) $this->module->validateSettings($this->settingsForCheck(['authentication-type' => 'cc', 'cc-token-endpoint' => '']));

        $this->assertStringContainsString('Ontology Id ont - The OAuth2 token endpoint is empty', $errors);
        $this->assertNotContains('POST -', $this->requestsSent());
    }

    public function testATokenTheServerHasNeverAcceptedIsNotRetried(): void
    {
        $this->withClientCredentials('old', false);
        FakeHttpTransport::$queue = [['{}', 401]];

        $this->module->searchOntology('test-cat', 'one', 20);

        $this->assertSame(['GET old'], $this->requestsSent());
    }

    public function testAServerThatRefusesEveryTokenCostsOneRequestPerSearch(): void
    {
        $this->withClientCredentials(null);
        FakeHttpTransport::$queue = [['{"access_token":"new"}', 200], ['{}', 401]];
        $this->module->searchOntology('test-cat', 'one', 20);

        FakeHttpTransport::$calls = [];
        FakeHttpTransport::$queue = [['{}', 401]];
        $this->module->searchOntology('test-cat', 'two', 20);

        $this->assertSame(['GET new'], $this->requestsSent());
    }

    public function testATokenThatWorkedIsReplacedWhenItIsLaterRefused(): void
    {
        $this->withClientCredentials('old', false);
        FakeHttpTransport::$queue = [[self::VS_BODY, 200]];
        $this->module->searchOntology('test-cat', 'one', 20);

        FakeHttpTransport::$calls = [];
        FakeHttpTransport::$queue = [['{}', 401], ['{"access_token":"new"}', 200], [self::VS_BODY, 200]];
        $this->assertSame(['1' => 'One'], $this->module->searchOntology('test-cat', 'one', 20));

        $this->assertSame(['GET old', 'POST -', 'GET new'], $this->requestsSent());
    }

    public function testBothSearchRequestsOfARetryCountForTheBreaker(): void
    {
        $this->withClientCredentials('old');
        $this->module->systemSettings['fhir-timeout'] = 1;
        FakeHttpTransport::$delay = 0.45;
        FakeHttpTransport::$queue = [['{}', 401], ['{"access_token":"new"}', 200], ['{}', 500]];

        $this->module->searchOntology('test-cat', 'one', 20);

        $this->assertSame(1, (int) $this->module->systemSettings['fhir_breaker_failures_test-cat']);
    }

    public function testASlowTokenRequestIsNotChargedToAFastRefusal(): void
    {
        $this->withClientCredentials(null);
        $this->module->systemSettings['fhir-timeout'] = 1;
        FakeHttpTransport::$delay = 0.5;
        FakeHttpTransport::$queue = [['{"access_token":"new"}', 200], ['{}', 400]];

        $this->module->searchOntology('test-cat', 'one', 20);

        $this->assertSame(0, (int) ($this->module->systemSettings['fhir_breaker_failures_test-cat'] ?? 0));
    }

    public function testATokenWhoseSearchFailedForAnotherReasonIsNotMarkedAccepted(): void
    {
        $accepted = 'ADVFHIR_' . hash('sha256', "https://auth.example.test/token\0id\0secret") . '_TOKEN_ACCEPTED';
        foreach ([[false, 0, 28], ['{}', 503, 0]] as [$body, $code, $errno]) {
            $this->clearSession();
            FakeHttpTransport::reset();
            $this->withClientCredentials(null);
            FakeHttpTransport::$queue = [['{"access_token":"new"}', 200], [$body, $code]];
            FakeHttpTransport::$errno = $errno;
            $this->module->searchOntology('test-cat', 'one', 20);

            $this->assertArrayNotHasKey($accepted, $_SESSION, "HTTP $code / errno $errno");
        }

        $this->clearSession();
        FakeHttpTransport::reset();
        $this->withClientCredentials(null);
        FakeHttpTransport::$queue = [['{"access_token":"new"}', 200], ['{}', 404]];
        $this->module->searchOntology('test-cat', 'one', 20);
        $this->assertSame('new', $_SESSION[$accepted] ?? null);
    }

    public function testASearchWithoutATokenMarksNoTokenAccepted(): void
    {
        $this->withClientCredentials(null);
        FakeHttpTransport::$queue = [['{"access_token":"new"}', 200], ['{}', 401]];
        $this->module->searchOntology('test-cat', 'one', 20);

        $this->module->subSettings['site-category-list'] = [$this->category()];
        FakeHttpTransport::$queue = [[self::VS_BODY, 200]];
        $this->module->searchOntology('test-cat', 'one', 20);

        $this->assertArrayNotHasKey('ADVFHIR_' . hash('sha256', "https://auth.example.test/token\0id\0secret") . '_TOKEN_ACCEPTED', $_SESSION);
    }

    public function testATokenEndpointWithSpacesAroundItIsUsedTrimmed(): void
    {
        FakeHttpTransport::$response = '{"access_token":"t"}';
        $this->module->validateSettings($this->settingsForCheck(['authentication-type' => 'cc',
            'cc-token-endpoint' => ' https://auth.example.test/token ', 'cc-client-id' => 'id', 'cc-client-secret' => 'secret']));
        $this->assertSame('https://auth.example.test/token', FakeHttpTransport::$calls[0]['url']);

        FakeHttpTransport::reset();
        $this->module->subSettings['site-category-list'] = [$this->category(['authentication-type' => 'cc',
            'cc-token-endpoint' => ' https://auth.example.test/token ', 'cc-client-id' => 'id', 'cc-client-secret' => 'secret'])];
        FakeHttpTransport::$response = '{"access_token":"t"}';
        $this->module->searchOntology('test-cat', 'one', 20);
        $this->assertSame('https://auth.example.test/token', FakeHttpTransport::$calls[0]['url']);
    }

    public function testASearchWithoutAuthenticationLeavesTheSessionAlone(): void
    {
        $this->module->subSettings['site-category-list'] = [$this->category()];
        FakeHttpTransport::$queue = [[self::VS_BODY, 200]];

        $this->module->searchOntology('test-cat', 'one', 20);

        $this->assertSame([], $_SESSION);
    }

    /** (a method, so Psalm doesn't take $_SESSION as empty after the module has written to it) */
    private function clearSession(): void
    {
        $_SESSION = [];
    }

    // --- REDCap's CA bundle and core's proxy rule ---

    private const BUNDLE = '/var/www/redcap/redcap_v17.6.10/Resources/misc/cacert.pem';
    private const BASE = 'https://ts.example.test/fhir';

    /**
     * A module whose REDCap-side inputs are set by the test: REDCap's CA bundle (null: the Control
     * Center setting is off), core's shouldUseProxy() (null: this REDCap hasn't got one), the proxy
     * host; fallback requests are recorded and answered from $streamResponses, in order.
     */
    private function moduleWithSeams(?string $bundle = self::BUNDLE, ?\Closure $coreProxyRule = null, string $proxyHost = ''): AdvancedFhirOntologyExternalModule
    {
        $module = new class extends AdvancedFhirOntologyExternalModule {
            public ?string $bundle = null;
            public ?\Closure $coreRule = null;
            public string $proxyHost = '';
            /** @var list<array{url: string, context: array<string, array<string, mixed>>}> */
            public array $streamRequests = [];
            /** @var list<array{0: string|false, 1: list<string>, 2: list<string>}> */
            public array $streamResponses = [];

            #[\Override]
            protected function redcapCaBundle(): ?string
            {
                return $this->bundle;
            }

            #[\Override]
            protected function coreProxyRule(): ?callable
            {
                return $this->coreRule;
            }

            #[\Override]
            protected function proxyHostname(): string
            {
                return $this->proxyHost;
            }

            #[\Override]
            protected function streamRequest(string $fullUrl, array $context): array
            {
                $this->streamRequests[] = ['url' => $fullUrl, 'context' => $context];
                return array_shift($this->streamResponses) ?? [false, [], []];
            }
        };
        $module->bundle = $bundle;
        $module->coreRule = $coreProxyRule;
        $module->proxyHost = $proxyHost;
        return $module;
    }

    /** The warnings PHP 8.3's stream wrapper gives for a certificate it can't verify. */
    private const CERTIFICATE_WARNINGS = [
        "file_get_contents(): SSL operation failed with code 1. OpenSSL Error messages:\nerror:0A000086:SSL routines::certificate verify failed",
        'file_get_contents(): Failed to enable crypto',
    ];

    public function testACertificateTheServersStoreCantVerifyIsRetriedWithRedcapsBundle(): void
    {
        $module = $this->moduleWithSeams();
        FakeHttpTransport::$queue = [[false, 0, 60], ['{"ok":true}', 200, 0]];

        $this->assertSame('{"ok":true}', $module->httpGet(self::BASE . '/metadata', [], self::BASE));

        $this->assertSame([null, self::BUNDLE], array_column(FakeHttpTransport::$calls, 'cainfo'));
        $this->assertTrue(FakeHttpTransport::$calls[1]['verify_peer']);
        $this->assertSame(2, FakeHttpTransport::$calls[1]['verify_host']);
    }

    public function testAStoreThatCantBeLoadedIsRetriedWithRedcapsBundle(): void
    {
        $module = $this->moduleWithSeams();
        FakeHttpTransport::$queue = [[false, 0, 77], ['{}', 200, 0]];

        $this->assertSame('{}', $module->httpPost(self::BASE . '/ValueSet/$expand', '{}', 'application/json', [], self::BASE));
        $this->assertSame([null, self::BUNDLE], array_column(FakeHttpTransport::$calls, 'cainfo'));
    }

    public function testAnInternalCaInTheServersStoreIsNotRetried(): void
    {
        $module = $this->moduleWithSeams();
        FakeHttpTransport::$response = '{}';

        $module->httpGet(self::BASE . '/metadata', [], self::BASE);
        $this->assertSame([null], array_column(FakeHttpTransport::$calls, 'cainfo'));
    }

    public function testNoRetryWhenRedcapsBundleSettingIsOffOrTheFileIsMissing(): void
    {
        $module = $this->moduleWithSeams(null);
        FakeHttpTransport::$httpCode = 0;
        FakeHttpTransport::$errno = 60;

        $this->assertFalse($module->httpGet(self::BASE . '/metadata', [], self::BASE));
        $this->assertCount(1, FakeHttpTransport::$calls);
    }

    public function testNoRetryAfterAFollowedRedirect(): void
    {
        $module = $this->moduleWithSeams();
        FakeHttpTransport::$httpCode = 0;
        FakeHttpTransport::$errno = 60;
        FakeHttpTransport::$redirectCount = 1;

        $module->httpPost(self::BASE . '/ValueSet/$expand', '{}', 'application/json', [], self::BASE, true);
        $this->assertCount(1, FakeHttpTransport::$calls, 'the first server already had the POST');
    }

    public function testOnlyTheOntologyThatChecksCertificatesRetriesWithRedcapsBundle(): void
    {
        $module = $this->moduleWithSeams();
        $module->subSettings['site-category-list'] = [
            $this->category(['ontology-id' => 'skips', 'skip-tls-verify' => true]),
            $this->category(['ontology-id' => 'checks']),
        ];
        // (with the check skipped no certificate error can happen; an errno 60 there is not retried either)
        FakeHttpTransport::$queue = [[false, 0, 60], [false, 0, 60], [json_encode(['expansion' => ['contains' => []]]), 200, 0]];

        $module->searchOntology('skips', 'term', 20);
        $module->searchOntology('checks', 'term', 20);

        $this->assertSame([null, null, self::BUNDLE], array_column(FakeHttpTransport::$calls, 'cainfo'));
    }

    public function testATokenRequestIsSentOnceOnTheRetry(): void
    {
        $module = $this->moduleWithSeams();
        FakeHttpTransport::$queue = [[false, 0, 60], ['{"access_token":"t","expires_in":3600}', 200, 0]];

        $this->assertSame('t', $module->getClientCredentialsToken('cat', 'https://auth.example.test/token', 'id', 'secret'));
        $this->assertSame([null, self::BUNDLE], array_column(FakeHttpTransport::$calls, 'cainfo'));
    }

    public function testTheRetryGetsOnlyTheTimeLeft(): void
    {
        $module = $this->moduleWithSeams();
        $module->systemSettings['fhir-timeout'] = '10';
        FakeHttpTransport::$queue = [[false, 0, 60], ['{}', 200, 0]];
        FakeHttpTransport::$totalTime = 2.5;

        $module->httpGet(self::BASE . '/metadata', [], self::BASE);

        $this->assertSame(10, FakeHttpTransport::$calls[0]['total_timeout']);
        $this->assertNull(FakeHttpTransport::$calls[0]['timeout_ms']);
        $this->assertSame(7500, FakeHttpTransport::$calls[1]['timeout_ms']);
        $this->assertSame(7500, FakeHttpTransport::$calls[1]['connect_timeout_ms']);
    }

    public function testNoRetryWhenTheTimeIsUsedUp(): void
    {
        $module = $this->moduleWithSeams();
        $module->systemSettings['fhir-timeout'] = '5';
        FakeHttpTransport::$httpCode = 0;
        FakeHttpTransport::$errno = 60;
        FakeHttpTransport::$totalTime = 4.95;

        $module->httpGet(self::BASE . '/metadata', [], self::BASE);
        $this->assertCount(1, FakeHttpTransport::$calls);
    }

    public function testBundleRetryTimeLeft(): void
    {
        $this->assertNull(FhirRequestPolicy::bundleRetryTimeLeft(false, 0, 10, 0.0), 'no bundle');
        $this->assertNull(FhirRequestPolicy::bundleRetryTimeLeft(true, 1, 10, 0.0), 'after a redirect');
        $this->assertSame(INF, FhirRequestPolicy::bundleRetryTimeLeft(true, 0, null, 3.0), 'no timeout');
        $this->assertSame(6.0, FhirRequestPolicy::bundleRetryTimeLeft(true, 0, '10', 4.0));
        $this->assertEqualsWithDelta(0.15, FhirRequestPolicy::bundleRetryTimeLeft(true, 0, 1, 0.85), 1e-9, 'just enough');
        $this->assertNull(FhirRequestPolicy::bundleRetryTimeLeft(true, 0, 1, 0.95), 'not enough');
    }

    public function testWhenBothStoresFailTheSettingsCheckSaysRedcapsBundleWasTried(): void
    {
        $module = $this->moduleWithSeams();
        FakeHttpTransport::$httpCode = 0;
        FakeHttpTransport::$errno = 60;

        $errors = (string) $module->validateSettings($this->settingsForCheck(['fhir-api-url' => self::BASE]));

        $this->assertCount(2, FakeHttpTransport::$calls);
        $this->assertSame([], $module->streamRequests, 'still not sent on the fallback');
        $this->assertStringContainsString("the server's TLS certificate could not be verified", $errors);
        $this->assertStringContainsString("Skip TLS certificate checks for this ontology's FHIR server and token endpoint", $errors);
        $this->assertStringContainsString("REDCap's CA bundle (Control Center, CA certificates) was tried as well", $errors);
    }

    public function testWithRedcapsBundleOffTheSettingsCheckMessageIsUnchanged(): void
    {
        $module = $this->moduleWithSeams(null);
        FakeHttpTransport::$httpCode = 0;
        FakeHttpTransport::$errno = 60;

        $errors = (string) $module->validateSettings($this->settingsForCheck(['fhir-api-url' => self::BASE]));

        $this->assertStringContainsString("the server's TLS certificate could not be verified", $errors);
        $this->assertStringNotContainsString("REDCap's CA bundle", $errors);
    }

    public function testTheFallbackRetriesWithRedcapsBundle(): void
    {
        $module = $this->moduleWithSeams();
        $module->systemSettings['fhir-timeout'] = '10';
        FakeHttpTransport::$httpCode = 0;
        $module->streamResponses = [[false, [], self::CERTIFICATE_WARNINGS], ['{}', ['HTTP/1.1 200 OK'], []]];

        $this->assertSame('{}', $module->httpGet(self::BASE . '/metadata', [], self::BASE));

        $this->assertCount(2, $module->streamRequests);
        $this->assertArrayNotHasKey('cafile', $module->streamRequests[0]['context']['ssl']);
        $this->assertSame(self::BUNDLE, $module->streamRequests[1]['context']['ssl']['cafile']);
        $this->assertLessThanOrEqual(10.0, $module->streamRequests[1]['context']['http']['timeout']);
        $this->assertGreaterThan(9.0, $module->streamRequests[1]['context']['http']['timeout']);
    }

    public function testTheFallbackDoesNotRetryWithoutRedcapsBundle(): void
    {
        $module = $this->moduleWithSeams(null);
        FakeHttpTransport::$httpCode = 0;
        $module->streamResponses = [[false, [], self::CERTIFICATE_WARNINGS]];

        $this->assertFalse($module->httpGet(self::BASE . '/metadata', [], self::BASE));
        $this->assertCount(1, $module->streamRequests);
    }

    public function testASuccessWithRedcapsBundleIsLoggedOncePerSessionPerHost(): void
    {
        $module = $this->moduleWithSeams();
        $lines = $this->captureLog(function () use ($module): void {
            for ($i = 0; $i < 3; $i++) {
                FakeHttpTransport::$queue = [[false, 0, 60], ['{}', 200, 0]];
                $module->httpGet(self::BASE . '/metadata', [], self::BASE);
            }
            FakeHttpTransport::$queue = [[false, 0, 60], ['{}', 200, 0]];
            $module->httpGet('https://other.example.test/fhir/metadata', [], 'https://other.example.test/fhir');
        });

        $this->assertSame(1, substr_count($lines, self::BASE . '/metadata was verified with REDCap\'s CA bundle'));
        $this->assertSame(1, substr_count($lines, 'https://other.example.test/fhir/metadata was verified with REDCap\'s CA bundle'));
    }

    public function testCoresProxyRuleDecidesWhereItExists(): void
    {
        $asked = [];
        $module = $this->moduleWithSeams(null, static function (string $url) use (&$asked): bool {
            $asked[] = $url;
            return true;
        }, 'http://proxy.example.test:3128');
        // (sameHostUrl() says REDCap's own host: core's rule, "proxy same host" on, still sends it via the proxy)
        FakeHttpTransport::$response = '{}';

        $module->httpGet(self::BASE . '/metadata', [], self::BASE);
        $module->httpPost(self::BASE . '/ValueSet/$expand', '{}', 'application/json', [], self::BASE);

        $this->assertSame(['http://proxy.example.test:3128', 'http://proxy.example.test:3128'], array_column(FakeHttpTransport::$calls, 'proxy'));
        $this->assertSame([self::BASE . '/metadata', self::BASE . '/ValueSet/$expand'], $asked);
    }

    public function testCoresProxyRuleCanSendARequestDirect(): void
    {
        $module = $this->moduleWithSeams(null, static fn (string $url): bool => false, 'http://proxy.example.test:3128');
        FakeHttpTransport::$sameHost = false;
        FakeHttpTransport::$response = '{}';

        $module->httpGet(self::BASE . '/metadata', [], self::BASE);
        $this->assertSame('', FakeHttpTransport::$calls[0]['proxy'], 'direct, not via a proxy from the environment');
    }

    public function testWithoutCoresRuleAProxyIsUsedForOtherHostsOnly(): void
    {
        $module = $this->moduleWithSeams(null, null, 'http://proxy.example.test:3128');
        FakeHttpTransport::$response = '{}';

        FakeHttpTransport::$sameHost = false;
        $module->httpGet(self::BASE . '/metadata', [], self::BASE);
        FakeHttpTransport::$sameHost = true;
        $module->httpGet(self::BASE . '/metadata', [], self::BASE);

        $this->assertSame(['http://proxy.example.test:3128', ''], array_column(FakeHttpTransport::$calls, 'proxy'));
    }

    public function testNoProxyIsSetWhenNoneIsConfigured(): void
    {
        $module = $this->moduleWithSeams(null, null, '');
        FakeHttpTransport::$sameHost = false;
        FakeHttpTransport::$httpCode = 0;
        $module->streamResponses = [['{}', ['HTTP/1.1 200 OK'], []]];

        $module->httpGet(self::BASE . '/metadata', [], self::BASE);

        $this->assertSame('', FakeHttpTransport::$calls[0]['proxy'], 'curl: none, not one from the environment');
        $this->assertArrayNotHasKey('proxy', $module->streamRequests[0]['context']['http'], 'the fallback');
    }

    public function testTheFallbackFollowsCoresProxyRule(): void
    {
        $module = $this->moduleWithSeams(null, static fn (string $url): bool => true, 'http://proxy.example.test:3128');
        FakeHttpTransport::$httpCode = 0;
        $module->streamResponses = [['{}', ['HTTP/1.1 200 OK'], []], ['{}', ['HTTP/1.1 200 OK'], []]];

        $module->httpGet(self::BASE . '/metadata', [], self::BASE);
        $module->httpPost(self::BASE . '/ValueSet/$expand', '{}', 'application/json', [], self::BASE);

        foreach ($module->streamRequests as $request) {
            $this->assertSame('tcp://proxy.example.test:3128', $request['context']['http']['proxy']);
            $this->assertTrue($request['context']['http']['request_fulluri']);
            $this->assertStringContainsString('Proxy-Authorization: Basic ' . base64_encode('proxyuser:proxypass'),
                $request['context']['http']['header']);
        }
        $this->assertCount(2, $module->streamRequests);
    }

    public function testAFailedRetryReportsTheFirstFailureAndIsNotSentOnTheFallback(): void
    {
        $module = $this->moduleWithSeams();
        // (the server's store couldn't be loaded; the retry then ran out of the time left)
        FakeHttpTransport::$queue = [[false, 0, 77], [false, 0, CURLE_OPERATION_TIMEDOUT]];

        $errors = (string) $module->validateSettings($this->settingsForCheck(['fhir-api-url' => self::BASE]));

        $this->assertCount(2, FakeHttpTransport::$calls);
        $this->assertSame([], $module->streamRequests, 'not sent on the fallback');
        $this->assertStringContainsString("PHP's CA bundle on the REDCap server could not be loaded", $errors);
        $this->assertStringContainsString("REDCap's CA bundle (Control Center, CA certificates) was tried as well", $errors);
        $this->assertStringNotContainsString('no answer within', $errors);
    }

    public function testAFallbackRetryThatFailsAgainStillReportsTheCertificate(): void
    {
        $module = $this->moduleWithSeams();
        FakeHttpTransport::$httpCode = 0;
        $module->streamResponses = [[false, [], self::CERTIFICATE_WARNINGS], [false, [], ['file_get_contents(): read timed out']]];

        $errors = (string) $module->validateSettings($this->settingsForCheck(['fhir-api-url' => self::BASE]));

        $this->assertCount(2, $module->streamRequests);
        $this->assertStringContainsString("the server's TLS certificate could not be verified", $errors);
        $this->assertStringContainsString("REDCap's CA bundle (Control Center, CA certificates) was tried as well", $errors);
    }

    public function testTheBundleLogLineLeavesOutTheSearchAUserTyped(): void
    {
        $module = $this->moduleWithSeams();
        $lines = $this->captureLog(function () use ($module): void {
            FakeHttpTransport::$queue = [[false, 0, 60], ['{}', 200, 0]];
            $module->httpGet(self::BASE . '/ValueSet/$expand?filter=private-search-text', [], self::BASE);
        });

        $this->assertStringContainsString("was verified with REDCap's CA bundle", $lines);
        $this->assertStringNotContainsString('private-search-text', $lines);
    }

    public function testCoresProxyRuleNeedsAProxyToBeSet(): void
    {
        $module = $this->moduleWithSeams(null, static fn (string $url): bool => true, '');
        FakeHttpTransport::$httpCode = 0;
        $module->streamResponses = [['{}', ['HTTP/1.1 200 OK'], []]];

        $module->httpGet(self::BASE . '/metadata', [], self::BASE);
        $this->assertSame('', FakeHttpTransport::$calls[0]['proxy']);
        $this->assertArrayNotHasKey('proxy', $module->streamRequests[0]['context']['http'], 'the fallback');
        $this->assertArrayNotHasKey('request_fulluri', $module->streamRequests[0]['context']['http']);
    }

    /** The warnings PHP 8.3's stream wrapper gives when openssl.cafile names a missing file. */
    private const CA_FILE_WARNINGS = [
        "failed loading cafile stream: `/etc/ssl/missing.pem'",
        'file_get_contents(): Failed to enable crypto',
    ];

    public function testTheFallbackRetriesWithRedcapsBundleWhenPhpsCaFileCantBeLoaded(): void
    {
        $module = $this->moduleWithSeams();
        FakeHttpTransport::$httpCode = 0;
        $module->streamResponses = [[false, [], self::CA_FILE_WARNINGS], ['{}', ['HTTP/1.1 200 OK'], []]];

        $this->assertSame('{}', $module->httpGet(self::BASE . '/metadata', [], self::BASE));
        $this->assertSame(self::BUNDLE, $module->streamRequests[1]['context']['ssl']['cafile']);
    }

    public function testAFallbackCaFileFailureIsReportedAsThisServersSetup(): void
    {
        $module = $this->moduleWithSeams(null);
        FakeHttpTransport::$httpCode = 0;
        $module->streamResponses = [[false, [], self::CA_FILE_WARNINGS]];

        $errors = (string) $module->validateSettings($this->settingsForCheck(['fhir-api-url' => self::BASE]));

        $this->assertCount(1, $module->streamRequests);
        $this->assertStringContainsString("PHP's CA bundle on the REDCap server could not be loaded", $errors);
    }

    public function testIsCaFileWarning(): void
    {
        $this->assertTrue(FhirRequestPolicy::isCaFileWarning(self::CA_FILE_WARNINGS));
        $this->assertTrue(FhirRequestPolicy::isCaFileWarning(["no valid certs found cafile stream: `/etc/ssl/empty.pem'"]));
        $this->assertFalse(FhirRequestPolicy::isCaFileWarning(self::CERTIFICATE_WARNINGS));
    }

    public function testARetryThatFindsTheCertificateUntrustedIsReportedWhenPhpsStoreCouldntBeLoaded(): void
    {
        $module = $this->moduleWithSeams();
        FakeHttpTransport::$queue = [[false, 0, 77], [false, 0, 60]];

        $errors = (string) $module->validateSettings($this->settingsForCheck(['fhir-api-url' => self::BASE]));

        $this->assertCount(2, FakeHttpTransport::$calls);
        $this->assertStringContainsString("the server's TLS certificate could not be verified", $errors);
        $this->assertStringContainsString('was tried as well', $errors);
    }

    public function testARetryThatGotPastTheCertificateIsWhatIsReported(): void
    {
        $module = $this->moduleWithSeams();
        // (verified with REDCap's bundle, then redirected to a server whose certificate fails)
        FakeHttpTransport::$queue = [[false, 0, 60], [false, 0, 60, 1]];

        $errors = (string) $module->validateSettings($this->settingsForCheck(['fhir-api-url' => self::BASE, 'follow-redirects' => true]));

        $this->assertCount(2, FakeHttpTransport::$calls);
        $this->assertSame([], $module->streamRequests, 'not sent on the fallback');
        $this->assertStringContainsString('the TLS certificate of the server it led to could not be verified', $errors);
    }
}
