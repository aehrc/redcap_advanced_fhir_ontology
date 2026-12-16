<?php
/**
 *
 *
 * CSIRO Open Source Software Licence Agreement (variation of the BSD / MIT License)
 * Copyright (c) 2018, Commonwealth Scientific and Industrial Research Organisation (CSIRO) ABN 41 687 119 230.
 * All rights reserved. CSIRO is willing to grant you a licence to this FhirOntologyAutocompleteModule on the following terms, except where otherwise indicated for third party material.
 * Redistribution and use of this software in source and binary forms, with or without modification, are permitted provided that the following conditions are met:
 * Redistributions of source code must retain the above copyright notice, this list of conditions and the following disclaimer.
 * Redistributions in binary form must reproduce the above copyright notice, this list of conditions and the following disclaimer in the documentation and/or other materials provided with the distribution.
 * Neither the name of CSIRO nor the names of its contributors may be used to endorse or promote products derived from this software without specific prior written permission of CSIRO.
 * EXCEPT AS EXPRESSLY STATED IN THIS AGREEMENT AND TO THE FULL EXTENT PERMITTED BY APPLICABLE LAW, THE SOFTWARE IS PROVIDED "AS-IS". CSIRO MAKES NO REPRESENTATIONS, WARRANTIES OR CONDITIONS OF ANY KIND, EXPRESS OR IMPLIED, INCLUDING BUT NOT LIMITED TO ANY REPRESENTATIONS, WARRANTIES OR CONDITIONS REGARDING THE CONTENTS OR ACCURACY OF THE SOFTWARE, OR OF TITLE, MERCHANTABILITY, FITNESS FOR A PARTICULAR PURPOSE, NON-INFRINGEMENT, THE ABSENCE OF LATENT OR OTHER DEFECTS, OR THE PRESENCE OR ABSENCE OF ERRORS, WHETHER OR NOT DISCOVERABLE.
 * TO THE FULL EXTENT PERMITTED BY APPLICABLE LAW, IN NO EVENT SHALL CSIRO BE LIABLE ON ANY LEGAL THEORY (INCLUDING, WITHOUT LIMITATION, IN AN ACTION FOR BREACH OF CONTRACT, NEGLIGENCE OR OTHERWISE) FOR ANY CLAIM, LOSS, DAMAGES OR OTHER LIABILITY HOWSOEVER INCURRED.  WITHOUT LIMITING THE SCOPE OF THE PREVIOUS SENTENCE THE EXCLUSION OF LIABILITY SHALL INCLUDE: LOSS OF PRODUCTION OR OPERATION TIME, LOSS, DAMAGE OR CORRUPTION OF DATA OR RECORDS; OR LOSS OF ANTICIPATED SAVINGS, OPPORTUNITY, REVENUE, PROFIT OR GOODWILL, OR OTHER ECONOMIC LOSS; OR ANY SPECIAL, INCIDENTAL, INDIRECT, CONSEQUENTIAL, PUNITIVE OR EXEMPLARY DAMAGES, ARISING OUT OF OR IN CONNECTION WITH THIS AGREEMENT, ACCESS OF THE SOFTWARE OR ANY OTHER DEALINGS WITH THE SOFTWARE, EVEN IF CSIRO HAS BEEN ADVISED OF THE POSSIBILITY OF SUCH CLAIM, LOSS, DAMAGES OR OTHER LIABILITY.
 * APPLICABLE LEGISLATION SUCH AS THE AUSTRALIAN CONSUMER LAW MAY APPLY REPRESENTATIONS, WARRANTIES, OR CONDITIONS, OR IMPOSES OBLIGATIONS OR LIABILITY ON CSIRO THAT CANNOT BE EXCLUDED, RESTRICTED OR MODIFIED TO THE FULL EXTENT SET OUT IN THE EXPRESS TERMS OF THIS CLAUSE ABOVE "CONSUMER GUARANTEES".  TO THE EXTENT THAT SUCH CONSUMER GUARANTEES CONTINUE TO APPLY, THEN TO THE FULL EXTENT PERMITTED BY THE APPLICABLE LEGISLATION, THE LIABILITY OF CSIRO UNDER THE RELEVANT CONSUMER GUARANTEE IS LIMITED (WHERE PERMITTED AT CSIRO'S OPTION) TO ONE OF FOLLOWING REMEDIES OR SUBSTANTIALLY EQUIVALENT REMEDIES:
 * (a)               THE REPLACEMENT OF THE SOFTWARE, THE SUPPLY OF EQUIVALENT SOFTWARE, OR SUPPLYING RELEVANT SERVICES AGAIN;
 * (b)               THE REPAIR OF THE SOFTWARE;
 * (c)               THE PAYMENT OF THE COST OF REPLACING THE SOFTWARE, OF ACQUIRING EQUIVALENT SOFTWARE, HAVING THE RELEVANT SERVICES SUPPLIED AGAIN, OR HAVING THE SOFTWARE REPAIRED.
 * IN THIS CLAUSE, CSIRO INCLUDES ANY THIRD PARTY AUTHOR OR OWNER OF ANY PART OF THE SOFTWARE OR MATERIAL DISTRIBUTED WITH IT.  CSIRO MAY ENFORCE ANY RIGHTS ON BEHALF OF THE RELEVANT THIRD PARTY.
 * Third Party Components
 * The following third party components are distributed with the Software.  You agree to comply with the licence terms for these components as part of accessing the Software.  Other third party software may also be identified in separate files distributed with the Software.
 *
 *
 *
 */

namespace AEHRC\AdvancedFhirOntologyExternalModule;

use ExternalModules\AbstractExternalModule;
use ExternalModules\ExternalModules;

require_once __DIR__ . '/FhirRequestPolicy.php';


class AdvancedFhirOntologyExternalModule extends AbstractExternalModule implements \OntologyProvider
{
    /**
     * Where the latest httpGet()/httpPost() was redirected to when it refused to follow
     * (credentials stripped; '' if the response named nowhere), else null - so validateSettings()
     * can tell the admin. Reset at the start of every call.
     */
    private ?string $lastRefusedRedirect = null;

    /** Whether $lastRefusedRedirect was refused by the file_get_contents fallback, which never follows. */
    private bool $lastRefusalByFallback = false;

    /** Whether the latest request, following redirects, ended on one curl couldn't follow to the end. */
    private bool $lastRedirectIncomplete = false;

    /** Whether the latest request failed because the server's TLS certificate couldn't be verified. */
    private bool $lastTlsFailure = false;

    /** Whether the latest getClientCredentialsToken()'s token came from the session cache. */
    private bool $lastTokenFromCache = false;

    /** Whether the latest request failed because PHP's CA bundle on this server couldn't be loaded. */
    private bool $lastCaBundleFailure = false;

    /** Whether the latest certificate failure was on a server a redirect led to, not the configured one. */
    private bool $lastTlsAfterRedirect = false;

    /** Whether the latest request was sent again with REDCap's CA bundle after the server's own store failed it. */
    private bool $lastRedcapBundleTried = false;

    /** Whether the latest request ran out of time. */
    private bool $lastTimedOut = false;

    /** The start of the latest refused response's body (an OAuth2 error, an OperationOutcome), else null. */
    private ?string $lastErrorBody = null;

    /** The latest request's status, if the server refused it (400 or above), else null. */
    private ?int $lastHttpStatus = null;

    /** Session key: hosts whose certificate REDCap's CA bundle verified, already logged this session. */
    private const REDCAP_BUNDLE_SESSION_KEY = 'ADVFHIR_REDCAP_CA_BUNDLE_USED';

    private const SKIP_TLS_SETTING_NAME = "Skip TLS certificate checks for this ontology's FHIR server and token endpoint";

    /**
     * Makes this module's ontologies available to REDCap. Done here rather than in a constructor,
     * which REDCap's module security scan rejects: REDCap calls this hook on every page of a project
     * the module is enabled in, including the three that use ontology providers (the Online
     * Designer, its field editor, and the auto-suggest lookup behind data entry and surveys, which
     * is AJAX and fires no other hook). OntologyManager keys providers by service prefix, so a
     * second call changes nothing.
     */
    public function redcap_every_page_before_render($project_id)
    {
        \OntologyManager::getOntologyManager()->addProvider($this);
    }



    public function validateSettings($settings)
    {
        $errors = '';

        $ontologyIds = array();
        $ontologyNames = array();
        $ontologyIdValues = $settings['ontology-id'];
        $ontologyNameValues = $settings['ontology-name'];
        $codeTemplates = $settings['code-template'];
        $displayTemplates = $settings['display-template'];
        $rnrFlags = $settings['return-no-result'];
        $rnrLabels = $settings['no-result-label'];
        $rnrCodes = $settings['no-result-code'];
        $fhirUrls = $settings['fhir-api-url'];
        $authTypes = $settings['authentication-type'];
        $authEndpoints = $settings['cc-token-endpoint'];
        $clientIds = $settings['cc-client-id'];
        $clientSecrets = $settings['cc-client-secret'];
        $basicUserIds = $settings['basic-user-id'];
        $basicUserPasswords = $settings['basic-user-password'];
        $followRedirectFlags = $settings['follow-redirects'] ?? [];
        $skipTlsFlags = $settings['skip-tls-verify'] ?? [];
        $valueSetTypes = $settings['valueset-type'];
        $valuesets = $settings['valueset'];
        $priorityCodes = $settings['priority-codes'];
        $priorityMaxFetches = $settings['priority-max-fetch'];
        $bannedCodes = $settings['banned-codes'];



        foreach ($ontologyIdValues as $key => $id) {

            // check id is valid and not duplicated.
            if ($id != strip_tags($id)
                || strpos($id, "'") !== false
                || strpos($id, '"') !== false
            ) {
                $errors .= "Ontology ID has illegal characters - " . $this->forDialog($id) . "\n";
            }
            if (array_key_exists($id, $ontologyIds)){
                $errors .= "Ontology ID has duplicates - " . $this->forDialog($id) . "\n";
            }
            else {
                $ontologyIds[$id] = true;
            }

            // check name is valid and not duplicated.
            $name = $ontologyNameValues[$key];
            if ($name != strip_tags($name)) {
                $errors .= "Ontology Id " . $this->forDialog($id) . " - Ontology Name has illegal characters - " . $this->forDialog($name) . "\n";
            }
            if (array_key_exists($name, $ontologyNames)){
                $errors .= "Ontology Id " . $this->forDialog($id) . " - Ontology name is a duplicate - " . $this->forDialog($name) . "\n";
            }
            else {
                $ontologyNames[$name] = true;
            }

            // check code template is valid and contains ${CODE}
            $codeTemplate = $codeTemplates[$key];
            if ($codeTemplate != strip_tags($codeTemplate)) {
                $errors .= "Ontology Id " . $this->forDialog($id) . " - Code template has illegal characters - " . $this->forDialog($codeTemplate) . "\n";
            }
            if (strpos($codeTemplate, '${CODE}') === false){
                $errors .= "Ontology Id " . $this->forDialog($id) . ' - Code template should contain "${CODE}" : ' . $this->forDialog($codeTemplate) . "\n";
            }

            // check display template is valid and contains ${CODE} or ${DISPLAY}
            $displayTemplate = $displayTemplates[$key];
            if ($displayTemplate != strip_tags($displayTemplate)) {
                $errors .= "Ontology Id " . $this->forDialog($id) . " - Display template has illegal characters - " . $this->forDialog($displayTemplate) . "\n";
            }
            if (strpos($displayTemplate, '${CODE}') === false && strpos($displayTemplate, '${DISPLAY}') === false){
                $errors .= "Ontology Id " . $this->forDialog($id) . ' - Display template should contain either "${CODE}" or "${DISPLAY}" : ' . $this->forDialog($displayTemplate) . "\n";
            }

            // test return no result settings
            $rnr = $rnrFlags[$key];
            if ($rnr) {
                // check we have a code and label
                $label = trim($rnrLabels[$key]);
                $code = trim($rnrCodes[$key]);
                if ($label === '') {
                    $errors .= "Ontology Id " . $this->forDialog($id) . " - No Result Label is required\n";
                } else if ($label != strip_tags($label)) {
                    $errors .= "Ontology Id " . $this->forDialog($id) . " - No Results Label has illegal characters - " . $this->forDialog($label) . "\n";
                }

                if ($code === '') {
                    $errors .= "Ontology Id " . $this->forDialog($id) . " - No Result Code is required\n";
                } else if ($code != strip_tags($code)
                    || strpos($code, "'") !== false
                    || strpos($code, '"') !== false
                ) {
                    $errors .= "Ontology Id " . $this->forDialog($id) . " - No Results Code has illegal characters - " . $this->forDialog($code) . "\n";
                }
            }

            // test fhir urls settings
            $fhirUrl = $fhirUrls[$key];
            if (!$fhirUrl){
                $errors .= "Ontology Id " . $this->forDialog($id) . " - FHIR API URL is required.\n";
            }
            else {
                $strlen = strlen($fhirUrl);
                if ('/' === $fhirUrl[$strlen - 1]) {
                    // remove trailing /
                    $fhirUrl = substr($fhirUrl, 0, $strlen - 1);
                }
                $headers = ['User-Agent: Redcap'];
                $authType = $authTypes[$key];
                if ($authType === 'basic') {
                    $authUser = $basicUserIds[$key];
                    $authPassword = $basicUserPasswords[$key];
                    $headers[] = 'Authorization: Basic ' . base64_encode($authUser . ':' . $authPassword);
                }
                // (checked with this ontology's "Follow HTTP redirects" and "Skip TLS certificate checks"
                // values being saved, not the stored ones)
                $followRedirects = FhirRequestPolicy::isTicked($followRedirectFlags[$key] ?? null);
                $skipTls = FhirRequestPolicy::isTicked($skipTlsFlags[$key] ?? null);
                $metadataHeaders = $headers;
                $tokenErrors = '';
                if ($authType === 'cc' && trim((string) ($authEndpoints[$key] ?? '')) === '') {
                    $tokenErrors .= "Ontology Id " . $this->forDialog($id) . " - The OAuth2 token endpoint is empty: enter the URL client credentials are exchanged at for a token\n";
                } elseif ($authType === 'cc') {
                    $authEndpoint = trim((string) $authEndpoints[$key]);
                    $clientId = $clientIds[$key];
                    $clientSecret = $clientSecrets[$key];

                    // get the access token
                    $params = array(
                        'grant_type' => 'client_credentials'
                    );
                    $headers = ['User-Agent: Redcap', 'Authorization: Basic ' . base64_encode($clientId . ':' . $clientSecret)];

                    try {
                        $response = $this->httpPost($authEndpoint, $params, 'application/x-www-form-urlencoded', $headers, $authEndpoint, $followRedirects, $skipTls);
                        if ($response === false) {
                            $advice = $this->requestFailureAdvice();
                            $tokenErrors .= "Ontology Id " . $this->forDialog($id) . " - Failed to get Authentication Token for fhir server at '" . $this->forDialog($authEndpoint) . "' - "
                                . ($advice !== '' ? ltrim($advice, ' -') : 'request failed or was refused') . "\n";
                        } else {
                            // a false or unparseable response decodes to null, and array_key_exists(null)
                            // is a fatal TypeError on PHP 8
                            $responseJson = is_string($response) ? json_decode($response, true) : null;
                            if (!is_array($responseJson)) {
                                $tokenErrors .= "Ontology Id " . $this->forDialog($id) . " - Failed to get Authentication Token for fhir server at '" . $this->forDialog($authEndpoint) . "' - no parseable response\n";
                            } else if (!array_key_exists('access_token', $responseJson)) {
                                $tokenErrors .= "Ontology Id " . $this->forDialog($id) . " - Failed to get Authentication Token for fhir server at '" . $this->forDialog($authEndpoint) . "' - no access_token in the response: " . substr((string) json_encode($response, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT), 0, 500) . "\n";
                            } else if (FhirRequestPolicy::bearerToken($responseJson['access_token']) === null) {
                                $tokenErrors .= "Ontology Id " . $this->forDialog($id) . " - The Authentication Token from '" . $this->forDialog($authEndpoint) . "' can't be sent in a header (it must be printable ASCII text with no spaces)\n";
                            } else {
                                // (the metadata probe goes with the token, as lookups do: a server may refuse it without)
                                $metadataHeaders[] = 'Authorization: Bearer ' . FhirRequestPolicy::bearerToken($responseJson['access_token']);
                            }
                        }
                    } catch (\Exception $e) {
                        $tokenErrors .= "Ontology Id " . $this->forDialog($id) . " - Failed to get Authentication Token for fhir server at '" . $this->forDialog($authEndpoint) . "' got exception: " . $this->forDialog($e->getMessage()) . "\n";
                    }
                }
                $metadata = $this->httpGet($fhirUrl . '/metadata', $metadataHeaders, $fhirUrl, $followRedirects, $skipTls);
                // (a 401/403 without the token that failed is the token error, already reported)
                $refusedForNoToken = $tokenErrors !== '' && in_array($this->lastHttpStatus, [401, 403], true);
                if ($metadata === FALSE && !$refusedForNoToken) {
                    $errors .= "Ontology Id " . $this->forDialog($ontologyIdValues[$key]) . " - Failed to get metadata for fhir server at '" . $this->forDialog($fhirUrl) . "'" . $this->requestFailureAdvice('/metadata') . "\n";
                }
                $errors .= $tokenErrors;
            }

            // test valueset
            $valueSetType = $valueSetTypes[$key];
            $valueSetValue = $valuesets[$key];
            if ($valueSetType === 'url'){
                // valueset should not be blank.
                if (!$valueSetValue){
                    $errors .= "Ontology Id " . $this->forDialog($id) . " - Valueset is required.";
                }
            } else if ($valueSetType === 'resource'){
                // valueset should be valid json
                $resource = json_decode($valueSetValue);
                if (is_null($resource)) {
                    $errors .= "Ontology Id " . $this->forDialog($id) . " - Invalid JSon : " . json_last_error_msg() . "\n";
                }
            }

            // test priority max fetch
            $priorityMaxFetch = trim($priorityMaxFetches[$key]);
            if ($priorityMaxFetch){
                if (!ctype_digit($priorityMaxFetch)){
                    $errors .= "Ontology Id " . $this->forDialog($id) . " - Priority Max Fetch should be an integer - " . $this->forDialog($priorityMaxFetch) . "\n";
                }
            }
        }

        return $errors;
    }

    /**
     * The OAuth2 error in the latest refused response's body (RFC 6749 5.2), as ": error - description",
     * or '' if there isn't one. From the remote server: the caller escapes it.
     */
    private function oauthError(): string
    {
        $body = $this->lastErrorBody !== null ? json_decode($this->lastErrorBody, true) : null;
        if (!is_array($body) || !isset($body['error']) || !is_string($body['error'])) {
            return '';
        }
        $description = isset($body['error_description']) && is_string($body['error_description']) ? ' - ' . $body['error_description'] : '';
        return ': ' . substr($body['error'] . $description, 0, 300);
    }

    /**
     * For a settings-check error: why the latest request failed and how to fix it (starting " - "),
     * if it was a redirect, a certificate or a refusal, else ''. $probeSuffix is the path the check
     * added to the configured URL (e.g. '/metadata'): it is taken off a redirect target, so the URL
     * shown is the one to enter. The target comes from the remote server, so it is escaped.
     */
    private function requestFailureAdvice(string $probeSuffix = ''): string
    {
        if ($this->lastCaBundleFailure) {
            return " - PHP's CA bundle on the REDCap server could not be loaded, so no certificate can be checked. Point"
                . ' curl.cainfo and openssl.cafile in php.ini at a CA bundle that exists' . $this->redcapBundleAdvice();
        }
        if ($this->lastTlsAfterRedirect) {
            return " - the server redirected the request, and the TLS certificate of the server it led to could not be"
                . ' verified. Check where the redirects lead: if that server is the right one, enter its URL here and fix its'
                . " certificate (a public certificate authority, or its certificate authority in PHP's CA bundle)";
        }
        if ($this->lastTlsFailure) {
            return " - the server's TLS certificate could not be verified (it may be self-signed, from an internal"
                . " certificate authority, expired, or for another host name). Give the server a certificate from a public"
                . " certificate authority, add its certificate authority to PHP's CA bundle (curl.cainfo / openssl.cafile),"
                . " or tick this ontology's \"" . self::SKIP_TLS_SETTING_NAME . "\"" . $this->redcapBundleAdvice();
        }
        if ($this->lastHttpStatus === 407) {
            return " - the proxy refused the request (HTTP 407): check the proxy settings in REDCap's Control Center";
        }
        if ($this->lastHttpStatus !== null) {
            return ' - the server answered HTTP ' . $this->lastHttpStatus
                . ($this->lastHttpStatus === 401 || $this->lastHttpStatus === 403 || $this->oauthError() !== ''
                    ? ' (check the authentication settings)' : '')
                . $this->forDialog($this->oauthError());
        }
        if ($this->lastTimedOut) {
            return ' - no answer within ' . $this->getFhirTimeout() . ' seconds (the "FHIR request timeout")';
        }
        if ($this->lastRedirectIncomplete) {
            return " - the server's redirects could not be followed to the end (more than 10, to a URL that is not http"
                . " or https, or to a server that did not answer). Enter the URL they end at";
        }
        if ($this->lastRefusedRedirect === null) {
            return '';
        }
        $target = FhirRequestPolicy::withoutQuery($this->lastRefusedRedirect);
        $suffixAt = strlen($target) - strlen($probeSuffix);
        if ($probeSuffix !== '' && $suffixAt > 0 && substr($target, $suffixAt) === $probeSuffix) {
            $target = substr($target, 0, $suffixAt);
        }
        $advice = " - the server redirected the request" . ($target !== '' ? " to '" . $this->forDialog($target) . "'" : '');
        if ($this->lastRefusalByFallback) {
            return $advice . ", and redirects are never followed when PHP's curl extension is unavailable or can't"
                . " complete the request. Enter the URL it redirects to";
        }
        return $advice . ", and redirects are not followed. Enter the URL it redirects to (the better fix), or tick"
            . " this ontology's \"Follow HTTP redirects from this ontology's FHIR server and token endpoint\"";
    }

    /**
     * Text from a setting or a remote server, for a settings-check error. REDCap shows the error in
     * a plain-text alert, but sends it as text/html, so < and > are escaped (no markup can form
     * without them) and nothing else: a URL's & and ' still read as they are.
     */
    private function forDialog($text): string
    {
        return str_replace(['<', '>'], ['&lt;', '&gt;'], (string) $text);
    }


    /**
     * return the name of the ontology service as it will be display on the service selection
     * drop down.
     */
    public function getProviderName()
    {
        return 'Advanced FHIR Ontologies';
    }


    /**
     * return the prefex used to denote ontologies provided by this provider.
     */
    public function getServicePrefix()
    {
        return 'ADVFHIR';
    }

    /**
     * Search API with a search term for a given ontology
     * Returns array of results with Notation as key and PrefLabel as value.
     */
    public function searchOntology($category, $search_term, $result_limit)
    {
        $siteCategories = $this->getSubSettings('site-category-list');
        $thisCategory = null;

        foreach ($siteCategories as $cat) {
            if ($cat['ontology-id'] === $category){
                $thisCategory = $cat;
                break;
            }
        }
        $results = array();
        $fhirFailed = false;
        // Set 20 as default limit
        $result_limit = (is_numeric($result_limit) ? $result_limit : 20);

        if ($thisCategory !== null){

            $priorityFetchAdd = $thisCategory['priority-max-fetch'];
            $fetchLimit = $result_limit + ($priorityFetchAdd ? (int)$priorityFetchAdd : 0);

            $headers = ['User-Agent: Redcap'];

            $fhirAuthType = $thisCategory['authentication-type'];

            // (this ontology's server only: off unless ticked, so isWithinBase() decides where requests go)
            $followRedirects = FhirRequestPolicy::isTicked($thisCategory['follow-redirects'] ?? null);
            // (checks the certificate unless this ontology's "Skip TLS certificate checks" is ticked)
            $skipTls = FhirRequestPolicy::isTicked($thisCategory['skip-tls-verify'] ?? null);
            // (a client-credentials token is added by sendWithAuth(), after the breaker check)
            if ('basic' === $fhirAuthType){
                $userId = $thisCategory['basic-user-id'];
                $userPassword = $thisCategory['basic-user-password'];
                $headers[] = 'Authorization: Basic ' . base64_encode($userId . ':' . $userPassword);
            }

            $fhirServerUrl = $thisCategory['fhir-api-url'];

            $valueSetType = $thisCategory['valueset-type'];
            $valueSet = $thisCategory['valueset'];
            $language = $thisCategory['fhir-display-language'];
            // Without this, every search sends the typed text to the FHIR server as a
            // filter, so nothing appears unless it happens to textually match the
            // server's display wording. For a small, fully-enumerated ValueSet this
            // makes it hard to browse - with return-all set, the filter is omitted
            // entirely (fetching the full/default expansion instead) and matches are
            // ranked locally below. Intended for small ValueSets only: it fetches the
            // entire expansion on every keystroke rather than a filtered subset.
            $returnAll = !empty($thisCategory['return-all']);

            $fhirFailed = false;
            $json = false;
            if ($this->isCircuitOpen($category)) {
                // This category's server (or its token endpoint) has failed repeatedly -
                // fail fast rather than tying up a web server process on a request we
                // already expect to time out, and send no token request either.
                $fhirFailed = true;
            }
            else {
                if ('url' === $valueSetType) {

                    //  Base URL + “/ValueSet/$expand?identifier=VS_ID&filter=SEARCH_TERM”
                    // need to escape the $expand in the url!
                    $expandParams = ['url' => $valueSet, 'count' => $fetchLimit];
                    if (!$returnAll) {
                        $expandParams['filter'] = $search_term;
                    }
                    if (!empty($language)){
                        $expandParams['displayLanguage'] = $language;
                    }
                    $url = $fhirServerUrl . "/ValueSet/\$expand?" . http_build_query($expandParams);

                    $send = fn (array $sendHeaders) => $this->httpGet($url, $sendHeaders, $fhirServerUrl, $followRedirects, $skipTls);
                }
                else {
                    // valueset is json
                    $resource = json_decode($valueSet, true);
                    $contentType = "application/json";

                    $postData = [
                        "resourceType" => "Parameters",
                        "parameter" => [
                            // 'count', not '_count' - $expand is a FHIR *operation*, not a
                            // plain resource search, so its count parameter is 'count' as
                            // defined by its OperationDefinition. '_count' is the REST
                            // search-result modifier used by plain searches; Ontoserver
                            // silently ignores it here rather than rejecting the request,
                            // so it had no effect at all (confirmed live against the real
                            // configured Ontoserver for redcap_fhir_ontology_provider's
                            // identical POST-based $expand call).
                            ["name" => "count", "valueInteger" => $fetchLimit],
                            ["name" => "valueSet", "resource" =>  $resource],
                        ]
                    ];
                    if (!$returnAll) {
                        array_unshift($postData['parameter'], ["name" => "filter", "valueString" => $search_term]);
                    }
                    if (!empty($language)){
                        $postData['parameter'][] = ["name" => 'displayLanguage', "valueCode" => $language];
                    }
                    $postData = json_encode($postData, JSON_UNESCAPED_SLASHES);

                    $url = $fhirServerUrl . '/ValueSet/$expand';
                    $send = fn (array $sendHeaders) => $this->httpPost($url, $postData, $contentType, $sendHeaders, $fhirServerUrl, $followRedirects, $skipTls);
                }
                // (null: no token, so nothing was sent - no lookup without the token it needs)
                $json = $this->sendWithAuth($category, $thisCategory, $headers, $send, $followRedirects, $skipTls);
                if (!is_string($json)) {
                    $json = false;
                    $fhirFailed = true;
                }
            }

            $codeTemplate = $thisCategory['code-template'];
            $displayTemplate = $thisCategory['display-template'];
            $templateKeys = ['${CODE}', '${SYSTEM}', '${DISPLAY}'];
            $allPriorityCodes = $thisCategory['priority-codes'];
            $priorityCodes = preg_split("/\r\n|\n|\r/", $allPriorityCodes);
            $allBannedCodes = $thisCategory['banned-codes'];
            $bannedCodes = preg_split("/\r\n|\n|\r/", $allBannedCodes);

            // Parse the JSON into an array
            $list = is_string($json) ? json_decode($json, true) : null;
            if (is_array($list) && isset($list['expansion']['contains'])) {
                $expansion = $list['expansion'];
                // Loop through results
                $core_results = array();
                $key_results = array();
                // Only meaningful for return-all: with a real filter sent to the
                // server, every returned entry already matches the search term, so
                // this key is uniform and doesn't affect sort order. With return-all,
                // the full unfiltered expansion comes back - entries matching the
                // typed text (code or display, case-insensitively) rank ahead of
                // non-matches, same priority-first/match-second order as
                // redcap_fhir_ontology_provider's @FHIR-ONTOLOGY-OPTIONS return-all.
                $matchKey_results = array();
                $hideChoice = $this->getHideChoice();
                foreach ($expansion['contains'] as $this_item) {
                    // code, display and system are not guaranteed present by FHIR
                    $code = isset($this_item['code']) ? $this_item['code'] : '';
                    $display = isset($this_item['display']) ? $this_item['display'] : $code;
                    $system = isset($this_item['system']) ? $this_item['system'] : '';
                    if ('' === $code) {
                        // nothing storable without a code - skip rather than templating it in
                        continue;
                    }
                    if (in_array($code, $bannedCodes)){
                        // code is banned, skip it
                        continue;
                    }
                    if (in_array($code, $hideChoice)){
                        // code is in hide choide, skip it
                        continue;
                    }
                    $sortKey = array_search($code, $priorityCodes);
                    if ($sortKey === false){
                        $sortKey = count($priorityCodes);
                    }
                    $key_results[] = $sortKey;
                    // Only computed for return-all: confirmed live against the real
                    // Ontoserver that filter=... does not do literal substring
                    // matching - a filter for "heart attack" legitimately returns
                    // "Myocardial infarction" (its real synonym), which this stripos()
                    // check would never recognize as a match. Applying this ranking
                    // unconditionally would silently demote that legitimately-relevant,
                    // server-matched result behind a less relevant one that merely
                    // contains the literal substring (e.g. "Fear of heart attack") -
                    // degrading the server's own relevance ranking for every normal
                    // (non-return-all) search, not just return-all's. With return-all,
                    // there's no server-side relevance signal to preserve in the first
                    // place (filter was omitted entirely), so this local heuristic is
                    // the only ranking available and only applies there.
                    $isMatch = !$returnAll
                        || ($search_term === '')
                        || (stripos($code, $search_term) !== false)
                        || (stripos($display, $search_term) !== false);
                    $matchKey_results[] = $isMatch ? 0 : 1;
                    $core_results[] = [$code, $system, $display];
                }
                // sort to put priority codes first, then (return-all only) matches
                // ahead of non-matches; array_multisort is stable (guaranteed since
                // PHP 8.0, this module's own floor), so ties keep their original
                // (server-returned) relative order.
                array_multisort($key_results, SORT_ASC, $matchKey_results, SORT_ASC, $core_results);
                foreach ($core_results as $index=>$r) {
                    if ($index >= $result_limit){
                        // not interested in more results
                        break;
                    }
                    $finalCode = str_replace($templateKeys, $r, $codeTemplate);
                    $finalDisplay = str_replace($templateKeys, $r, $displayTemplate);
                    $results[$finalCode] = $finalDisplay;
                }
            }
        }


        if (!$results && $thisCategory !== null && !$fhirFailed) {
            // no results found - unknown category already returns empty above,
            // nothing to fall back to. Also skipped when the FHIR call itself
            // failed (breaker open, transport failure) - that's not a genuine
            // "no matches" result, so it shouldn't be presented as one.
            $return_no_result = $thisCategory['return-no-result'];
            if ($return_no_result) {
                $no_result_label = $thisCategory['no-result-label'];
                $no_result_code = $thisCategory['no-result-code'];
                $results[$no_result_code] = $no_result_label;
            }
        }
        // Return array of results
        return array_slice($results, 0, $result_limit, true);
    }

    /**
     * Returns the field currently being searched's raw field_annotation
     * string, or null if there isn't one (or no field is being searched at
     * all). $Proj->metadata[$field] stores this under the raw DB column name
     * 'misc' - unlike REDCap::getDataDictionary()'s returned array, which
     * normalises it to 'field_annotation' (see Classes/MetaData.php's
     * getDataDictionaryHeaders()). An earlier version of this fast path both
     * read 'field_annotation' from $Proj->metadata (the wrong key) and never
     * pulled $Proj in via `global $Proj;` at all, so $Proj was always null
     * here and the fast path could never run in the first place - every
     * request fell through to the slower getDataDictionary() branch, or
     * silently found nothing at all if $_GET['pid'] wasn't set either.
     */
    private function getFieldAnnotation()
    {
        global $Proj;
        if (!isset($_GET['field'])) {
            return null;
        }
        $field = $_GET['field'];
        $project_id = isset($_GET['pid']) ? $_GET['pid'] : null;
        if (($project_id === null || (isset($Proj->project_id) && (string)$Proj->project_id === (string)$project_id))
                && isset($Proj->metadata[$field])) {
            return isset($Proj->metadata[$field]['misc']) ? $Proj->metadata[$field]['misc'] : null;
        }
        if ($project_id !== null) {
            $dd_array = \REDCap::getDataDictionary($project_id, 'array', false, array($field));
            return isset($dd_array[$field]['field_annotation']) ? $dd_array[$field]['field_annotation'] : null;
        }
        return null;
    }

    function getHideChoice()
    {
        $codesToHide=[];
        $annotations = $this->getFieldAnnotation();
        if ($annotations) {
            // @HIDECHOICE is also REDCap core's own built-in action tag (for a
            // different purpose, on real choice fields); reusing its name here
            // means this module's own use of it can never be registered in
            // REDCap's "@ Action Tags" popup (a module tag colliding with a
            // built-in one is silently dropped from that list, not shown -
            // see Design/action_tag_explain.php). @ADVANCED-FHIR-ONTOLOGY-HIDECHOICE
            // is a second, non-colliding tag name recognized for the same
            // purpose; both are supported and merged so existing fields using
            // @HIDECHOICE keep working unchanged.
            foreach (['@HIDECHOICE', '@ADVANCED-FHIR-ONTOLOGY-HIDECHOICE'] as $tagName) {
                $offset = 0;
                while (preg_match("/" . preg_quote($tagName, '/') . "='([^']*)'/", $annotations, $matches, PREG_OFFSET_CAPTURE, $offset) === 1){
                    $listedCodesStr = $matches[1][0];
                    $listedCodes = explode(',', $listedCodesStr);
                    foreach($listedCodes as $code){
                        array_push($codesToHide, trim($code));
                    }
                    $offset = $matches[0][1] + strlen($matches[0][0]);
                }
            }
        }

        return $codesToHide;
    }

    /**
     * Return a string which will be placed in the online designer for
     * selecting an ontology for the service.
     * When an ontology is selected it should make a javascript call to
     * update_ontology_selection($service, $category)
     *
     * The provider may include a javascript function
     * <service>_ontology_changed(service, category)
     * which will be called when the ontology selection is changed. This function
     * would update any UI elements is the service matches or clear the UI elemements
     * if they do not.
     */
    public function getOnlineDesignerSection()
    {
        $siteCategories = $this->getSubSettings('site-category-list');

        $categories = [];

        $categoryList = '';
        foreach ($siteCategories as $cat) {
            $category = $cat['ontology-id'];
            $name = $cat['ontology-name'];
            $categoryList .= "<option value='{$category}'>{$name}</option>\n";
        }

        $onlineDesignerJsUrl = $this->getUrl('js/online-designer.js');
        $onlineDesignerHtml = <<<EOD
<script src="{$onlineDesignerJsUrl}"></script>
<div style='margin-bottom:3px;'>
  Select Advanced FHIR Ontology to use:
</div>
<select id='advfhir_ontology_category' name='advfhir_ontology_category' 
            onchange="update_ontology_selection('ADVFHIR', this.options[this.selectedIndex].value)"
            class='x-form-text x-form-field' style='width:330px;max-width:330px;'>
        {$categoryList}
</select>
EOD;
        return $onlineDesignerHtml;
    }

    public function getLabelForValue($category, $value)
    {
        return $value;
    }




    /**
     * Maximum number of seconds allowed to connect to *and* fully complete a
     * request to the FHIR server. Applied as both curl's connect timeout and its
     * total-time timeout (see curlGetWithTotalTimeout()/curlPostWithTotalTimeout()),
     * so a server that accepts the connection and then stalls can no longer hold a
     * web server process open indefinitely - REDCap core's own http_get()/
     * http_post() helpers only ever set the connect timeout, confirmed by reading
     * Config/init_functions.php, which is why this module makes its own curl calls
     * instead of delegating to them.
     */
    public function getFhirTimeout()
    {
        return FhirRequestPolicy::resolveTimeout($this->getSystemSetting('fhir-timeout'));
    }

    /**
     * True while $category's circuit breaker is open, i.e. that category's own FHIR
     * server has failed repeatedly and we should fail fast instead of dialing out
     * again. Ported from redcap_fhir_ontology_provider, scoped per-category rather
     * than site-wide - unlike that module, a single site-wide fhir-api-url, this
     * module lets each category point at a completely different FHIR server, so one
     * category's dead server must not fail-fast every other category's healthy one.
     *
     * Once the open window elapses a caller that observes it re-arms the window
     * before returning false, so callers arriving behind it keep failing fast while
     * it probes the server. This is best-effort, not a guarantee - see
     * redcap_fhir_ontology_provider's identical isCircuitOpen() for the full
     * read/write-race caveat, which applies unchanged here.
     */
    public function isCircuitOpen($category)
    {
        $openUntil = $this->getSystemSetting('fhir_breaker_open_until_' . $category);
        $now = time();
        if (FhirRequestPolicy::isOpen($openUntil, $now)) {
            return true;
        }
        if (FhirRequestPolicy::needsRearm($openUntil, $now)) {
            $this->setSystemSetting('fhir_breaker_open_until_' . $category, $now + FhirRequestPolicy::BREAKER_OPEN_SECONDS);
        }
        return false;
    }

    /** Counts a failure for $category and opens its breaker once enough have accumulated. */
    public function recordFhirFailure($category)
    {
        $failures = FhirRequestPolicy::nextFailureCount($this->getSystemSetting('fhir_breaker_failures_' . $category));
        $this->setSystemSetting('fhir_breaker_failures_' . $category, $failures);
        if (FhirRequestPolicy::opensBreaker($failures)) {
            $this->setSystemSetting('fhir_breaker_open_until_' . $category, time() + FhirRequestPolicy::BREAKER_OPEN_SECONDS);
        }
    }

    /**
     * A failure only indicates server health if the call actually hung. A fast
     * rejection (e.g. a malformed valueset returning 4xx) must not trip the breaker
     * for every other project using this same category.
     */
    public function recordFhirFailureIfSlow($category, $elapsedSeconds)
    {
        if (FhirRequestPolicy::countsAsFailure($elapsedSeconds, $this->getFhirTimeout())) {
            $this->recordFhirFailure($category);
        }
    }

    public function recordFhirSuccess($category)
    {
        // only write when there is state to clear, so a healthy server costs no writes
        if ($this->getSystemSetting('fhir_breaker_failures_' . $category)) {
            $this->setSystemSetting('fhir_breaker_failures_' . $category, 0);
            $this->setSystemSetting('fhir_breaker_open_until_' . $category, 0);
        }
    }

    /** A request URL for the log: no credentials, and no query, which can hold the search a user typed. */
    private function requestForLogging($url): string
    {
        return FhirRequestPolicy::withoutQuery($this->urlForLogging($url));
    }

    /**
     * Returns $url with any embedded userinfo (user:pass@) stripped, for safe
     * inclusion in log messages. Falls back to the original value if it cannot
     * be parsed as a URL.
     */
    private function urlForLogging($url)
    {
        if (!is_string($url) || '' === $url) {
            return (string)$url;
        }
        $parts = parse_url($url);
        if (!is_array($parts) || (!isset($parts['user']) && !isset($parts['pass']))) {
            return $url;
        }
        $result = '';
        if (isset($parts['scheme'])) {
            $result .= $parts['scheme'] . '://';
        }
        if (isset($parts['host'])) {
            $result .= $parts['host'];
        }
        if (isset($parts['port'])) {
            $result .= ':' . $parts['port'];
        }
        if (isset($parts['path'])) {
            $result .= $parts['path'];
        }
        if (isset($parts['query'])) {
            $result .= '?' . $parts['query'];
        }
        return $result;
    }

    /**
     * @param string $base Every URL this module builds before calling httpGet() is
     *   checked against this with FhirRequestPolicy::isWithinBase(), so a malformed
     *   or hostile setting cannot make the module request a path or host outside
     *   the caller's intended server. Callers validating a candidate URL that has
     *   not been saved yet pass the same value as both $fullUrl and $base, which
     *   validates well-formedness only (isWithinBase(x, x) is trivially true), not
     *   containment.
     * @param bool $followRedirects The ontology's "Follow HTTP redirects" setting: false (the
     *   default) refuses a redirect, so isWithinBase() decides where every request goes.
     * @param bool $skipTls The ontology's "Skip TLS certificate checks" setting: false (the default)
     *   checks the server's certificate and host name.
     */
    public function httpGet($fullUrl, $headers, $base, $followRedirects = false, $skipTls = false)
    {
        $this->resetRequestState();
        $followRedirects = (bool) $followRedirects;
        $skipTls = (bool) $skipTls;
        if (!FhirRequestPolicy::isWithinBase($fullUrl, $base)) {
            error_log('AdvancedFhirOntologyExternalModule: httpGet refused URL outside configured base - url='
                . $this->requestForLogging($fullUrl) . ' base=' . $this->urlForLogging($base));
            return false;
        }
        $timeout = $this->getFhirTimeout();
        $curlResult = $this->curlGetWithTotalTimeout($fullUrl, $headers, $timeout, $followRedirects, $skipTls);
        if ($curlResult !== null) {
            return $curlResult;
        }
        // curl unavailable, or curl's own http_code was inconclusive (0) - REDCap
        // core's own http_get() falls through to file_get_contents in exactly the
        // same case, and its stream-context 'timeout' option is already a true
        // end-to-end limit (unlike curl's CONNECTTIMEOUT-only default), so no
        // further change is needed on this path.
        if (ini_get('allow_url_fopen')) {
            // Set http array for file_get_contents
            $headerText = '';
            foreach ($headers as $hvalue) {
                $headerText .= $hvalue . "\r\n";
            }
            // (never follows redirects, whatever the ontology's setting says: the stream wrapper would
            // send the Authorization header on to wherever one points)
            $http_array = array('method' => 'GET', 'header' => $headerText, 'timeout' => $timeout, 'follow_location' => 0);
            // If using a proxy
            if ($this->usesProxy($fullUrl)) {
                $http_array['proxy'] = str_replace(array('http://', 'https://'), array('tcp://', 'tcp://'), $this->proxyHostname());
                $http_array['request_fulluri'] = true;
                if (PROXY_USERNAME_PASSWORD != '') {
                    $proxy_auth = "Proxy-Authorization: Basic " . base64_encode(PROXY_USERNAME_PASSWORD);
                    if (isset($http_array['header'])) {
                        $http_array['header'] .= $proxy_auth . "\r\n";
                    } else {
                        $http_array['header'] = $proxy_auth . "\r\n";
                    }
                }
            }
            [$content, $responseHeaders] = $this->fallbackRequest($fullUrl, $http_array, $skipTls);
            // (a redirect isn't followed - see above - so it's a failure, as curl's own 404/5xx are,
            // rather than an empty answer)
            if ($content !== false && FhirRequestPolicy::isRedirectResponse($responseHeaders)) {
                $this->refuseRedirect($fullUrl, FhirRequestPolicy::redirectLocation($responseHeaders),
                    'configure the URL it points to (the file_get_contents fallback, used when curl is unavailable or'
                    . ' cannot complete the request, never follows redirects)', true);
                $content = false;
            }
        } else {
            $content = false;
        }
        // Return the response
        return $content;
    }

    /**
     * Core's own http_get()/http_post() follow up to 10 redirects; this module does that only
     * for an ontology whose "Follow HTTP redirects" setting is ticked. Otherwise a redirect is
     * refused (see curlResult()), so FhirRequestPolicy::isWithinBase() - checked before the
     * request - decides where every request goes.
     *
     * @param mixed $curl
     */
    private function setCurlRedirectOptions($curl, $followRedirects, bool $isPost = false): void
    {
        curl_setopt($curl, CURLOPT_FOLLOWLOCATION, (bool) $followRedirects);
        if ($followRedirects) {
            curl_setopt($curl, CURLOPT_AUTOREFERER, true);
            curl_setopt($curl, CURLOPT_MAXREDIRS, 10);
            // (http and https only - not ftp, which libcurl would otherwise follow too)
            curl_setopt($curl, CURLOPT_REDIR_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
            if ($isPost) {
                // (a POST stays a POST, body and all, on a 301 or 302, as browsers don't but a token request
                // needs; on a 303 libcurl makes it a GET, as HTTP says; 307 and 308 keep it anyway)
                curl_setopt($curl, CURLOPT_POSTREDIR, CURL_REDIR_POST_301 | CURL_REDIR_POST_302);
            }
        }
    }

    /** Clears what the latest request recorded about why it failed. */
    private function resetRequestState(): void
    {
        $this->lastRefusedRedirect = null;
        $this->lastRefusalByFallback = false;
        $this->lastRedirectIncomplete = false;
        $this->lastTlsFailure = false;
        $this->lastCaBundleFailure = false;
        $this->lastTlsAfterRedirect = false;
        $this->lastRedcapBundleTried = false;
        $this->lastTimedOut = false;
        $this->lastHttpStatus = null;
        $this->lastErrorBody = null;
    }

    /**
     * TLS certificate checks: the peer and its host name, unless the ontology's "Skip TLS
     * certificate checks" is ticked. (REDCap core never checks.)
     *
     * @param mixed $curl
     */
    private function setCurlTlsOptions($curl, bool $skipTls): void
    {
        curl_setopt($curl, CURLOPT_SSL_VERIFYPEER, !$skipTls);
        curl_setopt($curl, CURLOPT_SSL_VERIFYHOST, $skipTls ? 0 : 2);
    }

    /**
     * The file_get_contents fallback: never follows a redirect (follow_location 0, set by the
     * caller), checks the certificate unless skipped, and records a refusal (400 or above) with the
     * start of its body, as curl's does, or a certificate failure.
     *
     * @param array<string, mixed> $httpOptions
     * @return array{0: string|false, 1: list<string>} the body (false on failure) and the response's header lines
     */
    private function fallbackRequest(string $fullUrl, array $httpOptions, bool $skipTls): array
    {
        // (ignore_errors: a refusal's body comes back too, for its OAuth2 error)
        $context = [
            'http' => $httpOptions + ['ignore_errors' => true],
            'ssl' => ['verify_peer' => !$skipTls, 'verify_peer_name' => !$skipTls],
        ];
        $started = microtime(true);
        [$content, $responseHeaders, $warnings] = $this->streamRequest($fullUrl, $context);
        if ($content === false && !$skipTls && (FhirRequestPolicy::isCertificateWarning($warnings) || FhirRequestPolicy::isCaFileWarning($warnings))) {
            // (as curl's: once more with REDCap's CA bundle - see withRedcapCaBundleRetry(); the
            // fallback never follows a redirect, so the failure was on the first connection)
            $bundle = $this->redcapCaBundle();
            $timeLeft = FhirRequestPolicy::bundleRetryTimeLeft($bundle !== null, 0, $httpOptions['timeout'] ?? null,
                microtime(true) - $started);
            if ($bundle !== null && $timeLeft !== null) {
                $this->lastRedcapBundleTried = true;
                $context['ssl']['cafile'] = $bundle;
                if (is_finite($timeLeft)) {
                    $context['http']['timeout'] = $timeLeft;
                }
                $retry = $this->streamRequest($fullUrl, $context);
                // (failed again without an answer: the first attempt's certificate failure is the one
                // to report)
                if ($retry[0] !== false || $retry[1] !== []) {
                    [$content, $responseHeaders, $warnings] = $retry;
                    $this->noteRedcapBundleUsed($fullUrl);
                }
            }
        }
        $status = FhirRequestPolicy::responseStatus($responseHeaders);
        if ($status !== null && $status >= 400) {
            $this->lastHttpStatus = $status;
            $this->lastErrorBody = is_string($content) ? substr($content, 0, 2000) : null;
            error_log('AdvancedFhirOntologyExternalModule: ' . $this->requestForLogging($fullUrl) . ' answered HTTP ' . $status);
            return [false, $responseHeaders];
        }
        if ($content === false) {
            if (FhirRequestPolicy::isCaFileWarning($warnings)) {
                // (this server's setup, not the remote certificate - as curl's errno 77)
                $this->lastCaBundleFailure = true;
                error_log('AdvancedFhirOntologyExternalModule: PHP\'s CA bundle could not be loaded for ' . $this->requestForLogging($fullUrl)
                    . ' - check curl.cainfo / openssl.cafile in php.ini' . $this->redcapBundleAdvice());
            } elseif (FhirRequestPolicy::isCertificateWarning($warnings)) {
                $this->lastTlsFailure = true;
                error_log('AdvancedFhirOntologyExternalModule: the TLS certificate of ' . $this->requestForLogging($fullUrl)
                    . ' could not be verified - see the ontology\'s "' . self::SKIP_TLS_SETTING_NAME . '"' . $this->redcapBundleAdvice());
            }
        }
        return [$content, $responseHeaders];
    }

    /**
     * file_get_contents() with this stream context, and every warning it raised: a certificate
     * failure is an early one, before "Failed to open stream", so error_get_last() can't see it.
     * (A seam for tests.)
     *
     * @param array<string, array<string, mixed>> $context
     * @return array{0: string|false, 1: list<string>, 2: list<string>} the body, the response's header lines, the warnings
     */
    protected function streamRequest(string $fullUrl, array $context): array
    {
        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = $message;
            return true;
        });
        try {
            $content = file_get_contents($fullUrl, false, stream_context_create($context));
        } finally {
            restore_error_handler();
        }
        return [$content, $http_response_header ?? [], $warnings];
    }

    /**
     * What a curl helper returns for a finished request - see curlGetWithTotalTimeout()'s
     * docblock. A redirect that wasn't followed, a refusal (400 or above), a timeout and a
     * certificate that couldn't be verified are definite failures (false), recorded for
     * validateSettings(), and logged.
     *
     * @param mixed $response
     * @param mixed $info curl_getinfo()'s array
     * @return string|false|null
     */
    private function curlResult($fullUrl, $response, $info, $followRedirects, int $errno = 0)
    {
        $status = is_array($info) && isset($info['http_code']) ? (int) $info['http_code'] : 0;
        if (FhirRequestPolicy::isRedirectStatus($status)) {
            if (!$followRedirects) {
                $this->refuseRedirect($fullUrl, $info['redirect_url'] ?? null,
                    'configure the URL it points to, or tick the ontology\'s "Follow HTTP redirects" setting');
                return false;
            }
            // (still a redirect after following: more than 10, to a scheme other than http/https, or
            // somewhere curl couldn't reach)
            $this->lastRedirectIncomplete = true;
            error_log('AdvancedFhirOntologyExternalModule: could not follow the redirects from ' . $this->requestForLogging($fullUrl)
                . ' to the end (more than 10, to a URL that is not http or https, or to a server that did not answer)');
            return false;
        }
        if ($status >= 400) {
            $this->lastHttpStatus = $status;
            $this->lastErrorBody = is_string($response) ? substr($response, 0, 2000) : null;
            error_log('AdvancedFhirOntologyExternalModule: ' . $this->requestForLogging($fullUrl) . ' answered HTTP ' . $status);
            return false;
        }
        if ($status != 0) {
            return $response;
        }
        if (is_array($info) && (int) ($info['http_connectcode'] ?? 0) === 407) {
            // (the proxy wants credentials: the fallback would go through the same proxy)
            $this->lastHttpStatus = 407;
            error_log('AdvancedFhirOntologyExternalModule: the proxy refused the request to ' . $this->requestForLogging($fullUrl) . ' (HTTP 407)');
            return false;
        }
        if ($errno === CURLE_OPERATION_TIMEDOUT) {
            // (the timeout is the whole request's: not spent again on the fallback)
            $this->lastTimedOut = true;
            error_log('AdvancedFhirOntologyExternalModule: no answer from ' . $this->requestForLogging($fullUrl) . ' within the timeout');
            return false;
        }
        if (FhirRequestPolicy::isCaBundleError($errno)) {
            // (this server's own setup, not the remote certificate: the fallback would use the same bundle)
            $this->lastCaBundleFailure = true;
            error_log('AdvancedFhirOntologyExternalModule: PHP\'s CA bundle could not be loaded for ' . $this->requestForLogging($fullUrl)
                . ' - check curl.cainfo / openssl.cafile in php.ini' . $this->redcapBundleAdvice());
            return false;
        }
        if (FhirRequestPolicy::isCertificateError($errno)) {
            // (the fallback checks the certificate too, so it would only fail again)
            $this->lastTlsFailure = true;
            $this->lastTlsAfterRedirect = $followRedirects && is_array($info) && (int) ($info['redirect_count'] ?? 0) > 0;
            error_log('AdvancedFhirOntologyExternalModule: the TLS certificate of ' . $this->requestForLogging($fullUrl)
                . ' could not be verified - see the ontology\'s "' . self::SKIP_TLS_SETTING_NAME . '"' . $this->redcapBundleAdvice());
            return false;
        }
        if ($followRedirects && is_array($info) && (int) ($info['redirect_count'] ?? 0) > 0) {
            // (redirected, then the next server didn't answer: the fallback would only refuse the first redirect)
            $this->lastRedirectIncomplete = true;
            error_log('AdvancedFhirOntologyExternalModule: could not follow the redirects from ' . $this->requestForLogging($fullUrl)
                . ' to the end (more than 10, to a URL that is not http or https, or to a server that did not answer)');
            return false;
        }
        return null;
    }

    /** Where the latest httpGet()/httpPost() was redirected to, if it refused to follow ('' when nowhere was named), else null. */
    public function getLastRefusedRedirect(): ?string
    {
        return $this->lastRefusedRedirect;
    }

    /**
     * Record and log a redirect that wasn't followed, as a failed request.
     *
     * @param mixed $target where the response pointed (curl's redirect_url, or the Location header)
     */
    private function refuseRedirect(string $fromUrl, $target, string $why, bool $byFallback = false): void
    {
        $this->lastRefusalByFallback = $byFallback;
        $target = is_string($target) ? FhirRequestPolicy::resolveLocation($target, $fromUrl) : null;
        $this->lastRefusedRedirect = ($target !== null && $target !== '') ? $this->urlForLogging($target) : '';
        error_log('AdvancedFhirOntologyExternalModule: not following a redirect from ' . $this->requestForLogging($fromUrl)
            . ' to ' . ($this->lastRefusedRedirect !== '' ? json_encode(FhirRequestPolicy::withoutQuery($this->lastRefusedRedirect), JSON_UNESCAPED_SLASHES) : '(no Location)')
            . ' - ' . $why);
    }

    /**
     * This module's own copy of REDCap core's http_get()'s curl path (see
     * Config/init_functions.php), kept intentionally close to its option set,
     * with two differences: CURLOPT_TIMEOUT, bounding the entire request rather
     * than just the connect phase; and redirects, which core always follows but
     * this follows only for an ontology whose "Follow HTTP redirects" setting is
     * ticked (see setCurlRedirectOptions()). If REDCap core's own curl handling
     * changes, this module's copy does not follow it automatically and would need
     * updating to match.
     *
     * @return string|false|null Response body on success; false on a definite
     *   failure (a status of 400 or above, a redirect it was told not to follow,
     *   a timeout, or a certificate that couldn't be verified); null if curl is
     *   unavailable, or could not connect (http_code 0) - callers
     *   should fall back to something else in that case, matching core's own
     *   http_get()'s fallback to file_get_contents in exactly the same situation.
     */
    private function curlGetWithTotalTimeout($fullUrl, $headers, $timeout, $followRedirects = false, bool $skipTls = false)
    {
        if (!function_exists('curl_init')) {
            return null;
        }
        $attempt = function (?string $caFile, float $timeLeft) use ($fullUrl, $headers, $timeout, $followRedirects, $skipTls): array {
            return $this->curlGetAttempt($fullUrl, $headers, $timeout, $followRedirects, $skipTls, $caFile, $timeLeft);
        };
        [$response, $info, $errno] = $this->withRedcapCaBundleRetry($fullUrl, $attempt, $timeout, $skipTls);
        return $this->curlResult($fullUrl, $response, $info, $followRedirects, $errno);
    }

    /**
     * One curl GET for curlGetWithTotalTimeout(): with $caFile (REDCap's CA bundle) on a retry,
     * limited to $timeLeft seconds.
     *
     * @return array{0: mixed, 1: mixed, 2: int} curl_exec()'s answer, curl_getinfo(), curl_errno()
     */
    private function curlGetAttempt($fullUrl, $headers, $timeout, $followRedirects, bool $skipTls, ?string $caFile, float $timeLeft): array
    {
        $curl = curl_init();
        $this->setCurlRedirectOptions($curl, $followRedirects);
        $this->setCurlTlsOptions($curl, $skipTls);
        curl_setopt($curl, CURLOPT_VERBOSE, 0);
        curl_setopt($curl, CURLOPT_URL, $fullUrl);
        curl_setopt($curl, CURLOPT_RETURNTRANSFER, 1);
        curl_setopt($curl, CURLOPT_HTTPGET, true);
        if ($this->usesProxy($fullUrl)) {
            curl_setopt($curl, CURLOPT_PROXY, $this->proxyHostname());
            curl_setopt($curl, CURLOPT_PROXYUSERPWD, PROXY_USERNAME_PASSWORD);
        } else {
            // (REDCap's rule says direct: an empty proxy, so libcurl doesn't take one from the
            // http_proxy/https_proxy environment variables instead)
            curl_setopt($curl, CURLOPT_PROXY, '');
        }
        curl_setopt($curl, CURLOPT_FRESH_CONNECT, 1);
        if (is_numeric($timeout)) {
            curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, $timeout);
            // The one addition over core's own http_get(): bounds the whole
            // request, not just the connect phase.
            curl_setopt($curl, CURLOPT_TIMEOUT, $timeout);
        }
        $this->setCurlRetryOptions($curl, $caFile, $timeLeft);
        if (!empty($headers) && is_array($headers)) {
            curl_setopt($curl, CURLOPT_HTTPHEADER, $headers);
        }
        return $this->runCurl($curl);
    }

    /**
     * @param string $base See httpGet()'s docblock - identical containment check.
     * @param bool $followRedirects See httpGet()'s docblock.
     * @param bool $skipTls See httpGet()'s docblock.
     */
    public function httpPost($fullUrl, $postData, $contentType, $headers, $base, $followRedirects = false, $skipTls = false)
    {
        $this->resetRequestState();
        $followRedirects = (bool) $followRedirects;
        $skipTls = (bool) $skipTls;
        if (!FhirRequestPolicy::isWithinBase($fullUrl, $base)) {
            error_log('AdvancedFhirOntologyExternalModule: httpPost refused URL outside configured base - url='
                . $this->requestForLogging($fullUrl) . ' base=' . $this->urlForLogging($base));
            return false;
        }
        $timeout = $this->getFhirTimeout();
        $curlResult = $this->curlPostWithTotalTimeout($fullUrl, $postData, $contentType, $headers, $timeout, $followRedirects, $skipTls);
        if ($curlResult !== null) {
            return $curlResult;
        }
        // If params are given as an array, then convert to query string format, else leave as is
        if ($contentType == 'application/json') {
            // Send as JSON data
            $param_string = (is_array($postData)) ? json_encode($postData) : $postData;
        } elseif ($contentType == 'application/x-www-form-urlencoded') {
            // Send as Form encoded data
            $param_string = (is_array($postData)) ? http_build_query($postData, '', '&') : $postData;
        } else {
            // Send params as is (e.g., Soap XML string)
            $param_string = $postData;
        }
        if (ini_get('allow_url_fopen')) {
            // Set http array for file_get_contents
            // Set http array for file_get_contents
            $headerText = '';
            foreach ($headers as $hvalue) {
                $headerText .= $hvalue . "\r\n";
            }

            $http_array = array('method' => 'POST',
                'header' => "Content-type: $contentType" . "\r\n" . $headerText . "Content-Length: " . strlen($param_string) . "\r\n",
                'content' => $param_string,
                'timeout' => $timeout,
                // (never follows redirects, whatever the ontology's setting says: the stream wrapper would
                // send the Authorization header on to wherever one points)
                'follow_location' => 0
            );
            // If using a proxy
            if ($this->usesProxy($fullUrl)) {
                $http_array['proxy'] = str_replace(array('http://', 'https://'), array('tcp://', 'tcp://'), $this->proxyHostname());
                $http_array['request_fulluri'] = true;
                if (PROXY_USERNAME_PASSWORD != '') {
                    $http_array['header'] .= "Proxy-Authorization: Basic " . base64_encode(PROXY_USERNAME_PASSWORD) . "\r\n";
                }
            }

            [$content, $responseHeaders] = $this->fallbackRequest($fullUrl, $http_array, $skipTls);
            // (a redirect isn't followed - see above - so it's a failure, as curl's own 404/5xx are,
            // rather than an empty answer)
            if ($content !== false && FhirRequestPolicy::isRedirectResponse($responseHeaders)) {
                $this->refuseRedirect($fullUrl, FhirRequestPolicy::redirectLocation($responseHeaders),
                    'configure the URL it points to (the file_get_contents fallback, used when curl is unavailable or'
                    . ' cannot complete the request, never follows redirects)', true);
                $content = false;
            }

            // Return the content
            if ($content !== false) {
                return $content;
            } // If no content, check the headers to see if it's hiding there (why? not sure, but it happens)
            else {
                if (empty($responseHeaders)) {
                    // (the connection failed: no response at all)
                    return false;
                }
                $content = implode("", $responseHeaders);
                //  If header is a true header, then return false, else return the content found in the header
                return (substr($content, 0, 5) == 'HTTP/') ? false : $content;
            }
        }
        return false;
    }

    /**
     * This module's own copy of REDCap core's http_post()'s curl path (see
     * Config/init_functions.php), kept intentionally close to its option set,
     * with three differences: CURLOPT_TIMEOUT and redirects (see
     * curlGetWithTotalTimeout()'s docblock - the same reasoning applies here), and building the final header
     * list once rather than in two passes. Core's own http_post() first sets
     * CURLOPT_HTTPHEADER for the content-type header (when not form-urlencoded),
     * then - if custom headers are also present - overwrites it entirely with
     * just those headers (curl_setopt() replaces, it does not merge), silently
     * dropping the content-type header in that case; this module's own httpPost()
     * used to work around exactly that by appending its own 'Content-type'
     * header onto $headers before calling core's http_post(). Building the list
     * once here removes the need for that workaround.
     *
     * @return string|false|null Same meaning as curlGetWithTotalTimeout()'s
     *   return value - see its docblock.
     */
    private function curlPostWithTotalTimeout($fullUrl, $postData, $contentType, $headers, $timeout, $followRedirects = false, bool $skipTls = false)
    {
        if (!function_exists('curl_init')) {
            return null;
        }
        $attempt = function (?string $caFile, float $timeLeft) use ($fullUrl, $postData, $contentType, $headers, $timeout, $followRedirects, $skipTls): array {
            return $this->curlPostAttempt($fullUrl, $postData, $contentType, $headers, $timeout, $followRedirects, $skipTls, $caFile, $timeLeft);
        };
        [$response, $info, $errno] = $this->withRedcapCaBundleRetry($fullUrl, $attempt, $timeout, $skipTls);
        return $this->curlResult($fullUrl, $response, $info, $followRedirects, $errno);
    }

    /**
     * One curl POST for curlPostWithTotalTimeout(): see curlGetAttempt().
     *
     * @return array{0: mixed, 1: mixed, 2: int} curl_exec()'s answer, curl_getinfo(), curl_errno()
     */
    private function curlPostAttempt($fullUrl, $postData, $contentType, $headers, $timeout, $followRedirects, bool $skipTls, ?string $caFile, float $timeLeft): array
    {
        if ($contentType == 'application/json') {
            $paramString = (is_array($postData)) ? json_encode($postData) : $postData;
        } elseif ($contentType == 'application/x-www-form-urlencoded') {
            $paramString = (is_array($postData)) ? http_build_query($postData, '', '&') : $postData;
        } else {
            $paramString = $postData;
        }
        $curl = curl_init();
        $this->setCurlTlsOptions($curl, $skipTls);
        curl_setopt($curl, CURLOPT_VERBOSE, 0);
        $this->setCurlRedirectOptions($curl, $followRedirects, true);
        curl_setopt($curl, CURLOPT_URL, $fullUrl);
        curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
        // (CURLOPT_POST, not a custom POST method, so libcurl can make a 303 a GET)
        curl_setopt($curl, CURLOPT_POST, true);
        curl_setopt($curl, CURLOPT_POSTFIELDS, $paramString);
        if ($this->usesProxy($fullUrl)) {
            curl_setopt($curl, CURLOPT_PROXY, $this->proxyHostname());
            curl_setopt($curl, CURLOPT_PROXYUSERPWD, PROXY_USERNAME_PASSWORD);
        } else {
            // (REDCap's rule says direct: an empty proxy, so libcurl doesn't take one from the
            // http_proxy/https_proxy environment variables instead)
            curl_setopt($curl, CURLOPT_PROXY, '');
        }
        curl_setopt($curl, CURLOPT_FRESH_CONNECT, 1);
        if (is_numeric($timeout)) {
            curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, $timeout);
            curl_setopt($curl, CURLOPT_TIMEOUT, $timeout);
        }
        $this->setCurlRetryOptions($curl, $caFile, $timeLeft);
        $finalHeaders = ($contentType && $contentType !== 'application/x-www-form-urlencoded')
            ? ["Content-Type: $contentType", "Content-Length: " . strlen($paramString)]
            : [];
        if (!empty($headers) && is_array($headers)) {
            $finalHeaders = array_merge($finalHeaders, $headers);
        }
        if (!empty($finalHeaders)) {
            curl_setopt($curl, CURLOPT_HTTPHEADER, $finalHeaders);
        }
        return $this->runCurl($curl);
    }

    /**
     * curl_exec() and what curlResult() needs from it.
     *
     * @param mixed $curl
     * @return array{0: mixed, 1: mixed, 2: int} curl_exec()'s answer, curl_getinfo(), curl_errno()
     */
    private function runCurl($curl): array
    {
        $response = curl_exec($curl);
        $info = curl_getinfo($curl);
        if (is_array($info)) {
            // (a proxy's answer to an https CONNECT isn't the http_code, which stays 0)
            $info['http_connectcode'] = (int) curl_getinfo($curl, CURLINFO_HTTP_CONNECTCODE);
        }
        return [$response, $info, (int) curl_errno($curl)];
    }

    /**
     * A retry's options: REDCap's CA bundle, and the time the first attempt left (the _MS options
     * replace CONNECTTIMEOUT/TIMEOUT, set before this). Nothing on a first attempt.
     *
     * @param mixed $curl
     */
    private function setCurlRetryOptions($curl, ?string $caFile, float $timeLeft): void
    {
        if ($caFile === null) {
            return;
        }
        curl_setopt($curl, CURLOPT_CAINFO, $caFile);
        if (is_finite($timeLeft)) {
            $ms = max(1, (int) ceil($timeLeft * 1000));
            curl_setopt($curl, CURLOPT_CONNECTTIMEOUT_MS, $ms);
            curl_setopt($curl, CURLOPT_TIMEOUT_MS, $ms);
        }
    }

    /**
     * Runs $attempt (one curl request) and, when the web server's CA store couldn't verify the
     * certificate or couldn't be loaded, once more with REDCap's CA bundle - see
     * FhirRequestPolicy::bundleRetryTimeLeft() for when. The store is tried first so a terminology
     * server whose internal CA was added to it keeps working; REDCap's bundle is what core's own FHIR
     * client trusts when the Control Center "CA certificates" setting says so.
     *
     * @param callable(?string, float): array{0: mixed, 1: mixed, 2: int} $attempt
     * @return array{0: mixed, 1: mixed, 2: int}
     */
    private function withRedcapCaBundleRetry(string $fullUrl, callable $attempt, $timeout, bool $skipTls): array
    {
        $first = $attempt(null, INF);
        [, $info, $errno] = $first;
        $errnoFirst = $errno;
        if ($skipTls || (!FhirRequestPolicy::isCertificateError($errno) && !FhirRequestPolicy::isCaBundleError($errno))) {
            return $first;
        }
        $bundle = $this->redcapCaBundle();
        $timeLeft = FhirRequestPolicy::bundleRetryTimeLeft($bundle !== null,
            is_array($info) ? (int) ($info['redirect_count'] ?? 0) : 0, $timeout,
            is_array($info) ? (float) ($info['total_time'] ?? 0) : 0.0);
        if ($bundle === null || $timeLeft === null) {
            return $first;
        }
        $this->lastRedcapBundleTried = true;
        $second = $attempt($bundle, $timeLeft);
        $secondInfo = is_array($second[1]) ? $second[1] : [];
        // (the retry got past the certificate check REDCap's bundle was tried for: an answer, even an
        // error status, or a redirect followed)
        $verified = $second[2] === 0 || (int) ($secondInfo['http_code'] ?? 0) !== 0
            || (int) ($secondInfo['redirect_count'] ?? 0) > 0;
        if ($verified) {
            $this->noteRedcapBundleUsed($fullUrl);
            return $second;
        }
        if (FhirRequestPolicy::isCaBundleError($errnoFirst) && FhirRequestPolicy::isCertificateError($second[2])) {
            // (PHP's store couldn't be loaded, and with REDCap's bundle the certificate itself was
            // found untrusted: that is the failure to fix)
            return $second;
        }
        // (failed again, no further: the first attempt's failure is the one to report - the retry's may
        // be a timeout in what little time was left - and it isn't sent on to the fallback)
        return $first;
    }

    /**
     * REDCap's own CA bundle, if REDCap's Control Center "CA certificates" setting
     * (override_system_bundle_ca) says to use it and the file is there; else null. (A seam for tests.)
     */
    protected function redcapCaBundle(): ?string
    {
        if (!class_exists('\System') || !method_exists('\System', 'getConfigVals') || !defined('APP_PATH_DOCROOT')) {
            return null;
        }
        $config = \System::getConfigVals();
        if (!is_array($config) || (string) ($config['override_system_bundle_ca'] ?? '0') !== '1') {
            return null;
        }
        $path = APP_PATH_DOCROOT . 'Resources/misc/cacert.pem';
        return is_readable($path) ? $path : null;
    }

    /**
     * Logs, once a session for each host, that a certificate was verified only with REDCap's CA
     * bundle: autocomplete sends many lookups, and each would say the same.
     */
    private function noteRedcapBundleUsed(string $fullUrl): void
    {
        $host = strtolower((string) parse_url($fullUrl, PHP_URL_HOST));
        if (isset($_SESSION) && is_array($_SESSION)) {
            if (!empty($_SESSION[self::REDCAP_BUNDLE_SESSION_KEY][$host])) {
                return;
            }
            $_SESSION[self::REDCAP_BUNDLE_SESSION_KEY][$host] = true;
        }
        error_log('AdvancedFhirOntologyExternalModule: the TLS certificate of ' . $this->requestForLogging($fullUrl)
            . " was verified with REDCap's CA bundle (Control Center, CA certificates): the web server's own CA store"
            . ' could not verify it');
    }

    /** The settings check's note, when REDCap's CA bundle was tried as well and failed too. */
    private function redcapBundleAdvice(): string
    {
        return $this->lastRedcapBundleTried
            ? ". REDCap's CA bundle (Control Center, CA certificates) was tried as well"
            : '';
    }

    /**
     * Whether a request goes through REDCap's proxy: core's own rule (shouldUseProxy(), REDCap
     * 17.6+, which honours "Use the configured proxy for same-host requests?") where there is one,
     * else the rule core's http_get() used before it: a proxy is set and the host isn't REDCap's.
     */
    private function usesProxy(string $fullUrl): bool
    {
        $coreRule = $this->coreProxyRule();
        if ($coreRule !== null) {
            return $this->proxyHostname() !== '' && (bool) $coreRule($fullUrl);
        }
        return !sameHostUrl($fullUrl) && $this->proxyHostname() !== '';
    }

    /** Core's shouldUseProxy(), if this REDCap has it. (A seam for tests.) */
    protected function coreProxyRule(): ?callable
    {
        return function_exists('shouldUseProxy') ? 'shouldUseProxy' : null;
    }

    /** REDCap's proxy (PROXY_HOSTNAME), '' when none. (A seam for tests.) */
    protected function proxyHostname(): string
    {
        return defined('PROXY_HOSTNAME') ? (string) PROXY_HOSTNAME : '';
    }

    /**
     * Sends $category's lookup with its client-credentials token (if it uses one), and counts the
     * outcome for its circuit breaker (a success, or a failure after close to the timeout - the
     * lookup requests' time, a retry's included, not a token request's: a slow one that succeeded
     * isn't charged to a fast refusal). A token request that fails slowly counts on its own: a hanging token endpoint holds up every lookup as a hanging server does.
     * When the server answers 401 to a token from the session cache that it has accepted before -
     * revoked, or signed with a key it has rotated out - the token is dropped and the request sent
     * once more with a new one. A token it has never accepted isn't retried (a server that
     * refuses every token would otherwise cost a token request on every lookup), nor is a 403.
     *
     * @param array<string, mixed> $thisCategory
     * @param list<string> $headers the request's headers, without the token
     * @param callable(list<string>): (string|false) $send sends the request with these headers
     * @return string|false|null the body, false if the request failed, or null if no token
     *     could be obtained (nothing was sent)
     */
    private function sendWithAuth(string $category, array $thisCategory, array $headers, callable $send, bool $followRedirects, bool $skipTls)
    {
        $cc = 'cc' === ($thisCategory['authentication-type'] ?? null);
        $endpoint = trim((string) ($thisCategory['cc-token-endpoint'] ?? ''));
        $clientId = $thisCategory['cc-client-id'] ?? '';
        $clientSecret = $thisCategory['cc-client-secret'] ?? '';
        $fetchToken = function () use ($category, $endpoint, $clientId, $clientSecret, $followRedirects, $skipTls) {
            $fetchStartedAt = microtime(true);
            $token = $this->getClientCredentialsToken($category, $endpoint, $clientId, $clientSecret, $followRedirects, $skipTls);
            if ($token === false) {
                $this->recordFhirFailureIfSlow($category, microtime(true) - $fetchStartedAt);
            }
            return $token;
        };
        $token = $cc ? $fetchToken() : null;
        if ($token === false) {
            return null;
        }
        [, , $acceptedKey] = self::tokenCacheKeys($endpoint, $clientId, $clientSecret);
        $startedAt = microtime(true);
        $result = $send($token !== null ? array_merge($headers, ['Authorization: Bearer ' . $token]) : $headers);
        $elapsed = microtime(true) - $startedAt;
        if ($result === false && $token !== null && $this->lastHttpStatus === 401 && $this->lastTokenFromCache
            && ($_SESSION[$acceptedKey] ?? null) === $token) {
            error_log('AdvancedFhirOntologyExternalModule: the server for ontology ' . json_encode($category, JSON_INVALID_UTF8_SUBSTITUTE)
                . ' refused the cached access token - fetching a new one');
            $this->forgetClientCredentialsToken($endpoint, $clientId, $clientSecret);
            $token = $fetchToken();
            if ($token === false) {
                return null;
            }
            $startedAt = microtime(true);
            $result = $send(array_merge($headers, ['Authorization: Bearer ' . $token]));
            $elapsed += microtime(true) - $startedAt;
        }
        if ($token !== null && FhirRequestPolicy::tokenWasAccepted($result, $this->lastHttpStatus)) {
            // (the server took this token: a later 401 to it means it was revoked)
            $_SESSION[$acceptedKey] = $token;
        }
        if ($result === false) {
            $this->recordFhirFailureIfSlow($category, $elapsed);
        } else {
            $this->recordFhirSuccess($category);
        }
        return $result;
    }

    /**
     * The session keys a client-credentials token is cached under. Keyed by the endpoint, client
     * ID, AND client secret (see getClientCredentialsToken()).
     *
     * @return array{0: string, 1: string, 2: string} the token's key, its expiry's, and the key of
     *     the token the server last accepted
     */
    private static function tokenCacheKeys($tokenEndpoint, $clientId, $clientSecret): array
    {
        $cacheKeySuffix = hash('sha256', $tokenEndpoint . "\0" . $clientId . "\0" . $clientSecret);
        return ['ADVFHIR_' . $cacheKeySuffix . '_TOKEN', 'ADVFHIR_' . $cacheKeySuffix . '_TOKEN_EXPIRES',
            'ADVFHIR_' . $cacheKeySuffix . '_TOKEN_ACCEPTED'];
    }

    /** Drops a cached client-credentials token, so the next lookup fetches a new one. */
    private function forgetClientCredentialsToken($tokenEndpoint, $clientId, $clientSecret): void
    {
        [$tokenKey, $expireKey, $acceptedKey] = self::tokenCacheKeys($tokenEndpoint, $clientId, $clientSecret);
        unset($_SESSION[$expireKey], $_SESSION[$tokenKey], $_SESSION[$acceptedKey]);
    }

    public function getClientCredentialsToken($category, $tokenEndpoint, $clientId, $clientSecret, $followRedirects = false, $skipTls = false)
    {
        $this->lastTokenFromCache = false;
        $now = time();
        // Keyed by the endpoint, client ID, AND client secret (not just the
        // endpoint) - two categories can share a token endpoint while
        // authenticating as different clients (different scopes/permissions on
        // the auth server), and without the client ID in the key, the second
        // category to run in a session would silently reuse the first
        // category's cached token instead of authenticating as itself. The
        // secret is included too: two categories configured with the same
        // client ID but a different (e.g. mistyped, or rotated in one place
        // but not the other) secret must not share a token either - the second
        // category's own secret would then never actually be exercised, and a
        // configuration mistake would silently succeed off the back of the
        // first category's valid credentials instead of surfacing as an auth
        // failure. Hashed rather than concatenated as plain text so an unusual
        // client ID/secret (e.g. containing spaces, unicode, or an embedded
        // NUL byte) can't produce a key that collides with a differently-built
        // one - the null-byte separators below only disambiguate ordinary
        // component boundaries, not this edge case.
        [$tokenKey, $expireKey] = self::tokenCacheKeys($tokenEndpoint, $clientId, $clientSecret);
        if (array_key_exists($expireKey, $_SESSION) &&
            array_key_exists($tokenKey, $_SESSION)) {
            $expire = $_SESSION[$expireKey];
            if ($now < $expire) {
                // not expired - and still a token that can go in a header (one cached before that
                // check came in is fetched again)
                $cached = FhirRequestPolicy::bearerToken($_SESSION[$tokenKey]);
                if ($cached !== null) {
                    $this->lastTokenFromCache = true;
                    return $cached;
                }
            }
        }

        // get the access token
        $params = array(
            'grant_type' => 'client_credentials'
        );
        $headers = ['User-Agent: Redcap', 'Authorization: Basic ' . base64_encode($clientId . ':' . $clientSecret)];

        $clear = true;
        try {
            $response = $this->httpPost($tokenEndpoint, $params, 'application/x-www-form-urlencoded', $headers, $tokenEndpoint, $followRedirects, $skipTls);
            // a false or unparseable response decodes to null, and array_key_exists(null)
            // is a fatal TypeError on PHP 8
            $responseJson = is_string($response) ? json_decode($response, true) : null;
            if ($response === false && $this->lastHttpStatus !== null) {
                error_log("Failed to negotiate auth token : " . $this->requestForLogging($tokenEndpoint) . " answered HTTP " . $this->lastHttpStatus
                    . ($this->oauthError() !== '' ? ': ' . json_encode(substr($this->oauthError(), 2), JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES) : ''));
            } elseif (!is_array($responseJson)) {
                error_log("Failed to negotiate auth token : no parseable response from " . $this->urlForLogging($tokenEndpoint));
            } elseif (array_key_exists('access_token', $responseJson)) {
                // (it goes into an Authorization header: never one that could inject headers)
                $token = FhirRequestPolicy::bearerToken($responseJson['access_token']);
                if ($token === null) {
                    error_log("Failed to negotiate auth token : the access_token from " . $this->urlForLogging($tokenEndpoint) . " can't be sent in a header");
                } else {
                    $clear = false;
                    $_SESSION[$tokenKey] = $token;
                    // expires_in is SECONDS (RFC 6749) and $now is seconds - the previous
                    // * 1000 cached a 3600s token for roughly 41 days. Renew early by
                    // margin = min(60, floor(lifetime / 2)): a minute early for normal
                    // lifetimes, halfway through for very short ones, and never an expiry
                    // beyond the real one.
                    $lifetime = array_key_exists('expires_in', $responseJson)
                        ? (int)$responseJson['expires_in']
                        : 3600;
                    if ($lifetime < 1) {
                        $lifetime = 1;
                    }
                    $margin = (int)min(60, floor($lifetime / 2));
                    $_SESSION[$expireKey] = $now + $lifetime - $margin;
                }
            } elseif (array_key_exists('error', $responseJson)) {
                error_log("Failed to negotiate auth token : " . json_encode($responseJson['error'], JSON_INVALID_UTF8_SUBSTITUTE) . " - " . json_encode($responseJson['error_description'] ?? '', JSON_INVALID_UTF8_SUBSTITUTE));
            } else {
                error_log("Failed to negotiate auth token : no access_token in " . substr((string) json_encode($response, JSON_INVALID_UTF8_SUBSTITUTE), 0, 500));
            }
        } catch (\Exception $e) {
            $error_code = $e->getCode();
            $error_message = $e->getMessage();
            error_log("Failed to negotiate auth token : {$error_code} - {$error_message}");
        }
        if ($clear) {
            $this->forgetClientCredentialsToken($tokenEndpoint, $clientId, $clientSecret);
            return false;
        }
        return $_SESSION[$tokenKey];
    }

}

