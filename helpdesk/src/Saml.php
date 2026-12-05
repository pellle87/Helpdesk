<?php
/**
 * SAML 2.0 Service Provider (SP) utan externa bibliotek.
 *
 * Stöd:
 *  - SP-initierad inloggning (HTTP-Redirect för AuthnRequest, HTTP-POST för svaret)
 *  - Signerad Assertion och/eller signerat Response (RSA-SHA256 / RSA-SHA512)
 *  - Exclusive C14N med enveloped-signature
 *
 * Inte stöd (ännu): krypterade assertions, Single Logout.
 *
 * Säkerhet: data läses bara från det element som signaturen faktiskt täcker,
 * för att skydda mot "signature wrapping"-attacker.
 */

class Saml
{
    private const NS_SAMLP = 'urn:oasis:names:tc:SAML:2.0:protocol';
    private const NS_SAML  = 'urn:oasis:names:tc:SAML:2.0:assertion';
    private const NS_DS    = 'http://www.w3.org/2000/09/xmldsig#';

    private const C14N_EXCL         = 'http://www.w3.org/2001/10/xml-exc-c14n#';
    private const C14N_EXCL_COMMENT = 'http://www.w3.org/2001/10/xml-exc-c14n#WithComments';
    private const TRANSFORM_ENV     = 'http://www.w3.org/2000/09/xmldsig#enveloped-signature';

    private const SIGNATURE_ALGOS = [
        'http://www.w3.org/2001/04/xmldsig-more#rsa-sha256' => OPENSSL_ALGO_SHA256,
        'http://www.w3.org/2001/04/xmldsig-more#rsa-sha512' => OPENSSL_ALGO_SHA512,
    ];

    private const DIGEST_ALGOS = [
        'http://www.w3.org/2001/04/xmlenc#sha256' => 'sha256',
        'http://www.w3.org/2001/04/xmlenc#sha512' => 'sha512',
    ];

    // Tillåten klockskillnad mellan IdP och server
    private const CLOCK_SKEW = 180;

    public static function enabled(): bool
    {
        return (bool) config('saml.enabled', false);
    }

    public static function spEntityId(): string
    {
        return (string) (config('saml.sp_entity_id') ?: url('saml_metadata.php'));
    }

    public static function acsUrl(): string
    {
        return url('saml_acs.php');
    }

    // ---------------------------------------------------------
    // AuthnRequest
    // ---------------------------------------------------------

    /**
     * Bygg URL till IdP:n med en AuthnRequest (HTTP-Redirect-binding).
     *
     * @return array{url:string, request_id:string}
     */
    public static function buildLoginRedirect(string $relayState): array
    {
        $requestId = '_' . bin2hex(random_bytes(20));
        $issueTime = gmdate('Y-m-d\TH:i:s\Z');

        $xml = '<samlp:AuthnRequest'
            . ' xmlns:samlp="' . self::NS_SAMLP . '"'
            . ' xmlns:saml="' . self::NS_SAML . '"'
            . ' ID="' . $requestId . '"'
            . ' Version="2.0"'
            . ' IssueInstant="' . $issueTime . '"'
            . ' Destination="' . htmlspecialchars((string) config('saml.idp_sso_url'), ENT_XML1) . '"'
            . ' AssertionConsumerServiceURL="' . htmlspecialchars(self::acsUrl(), ENT_XML1) . '"'
            . ' ProtocolBinding="urn:oasis:names:tc:SAML:2.0:bindings:HTTP-POST">'
            . '<saml:Issuer>' . htmlspecialchars(self::spEntityId(), ENT_XML1) . '</saml:Issuer>'
            . '<samlp:NameIDPolicy Format="urn:oasis:names:tc:SAML:1.1:nameid-format:unspecified" AllowCreate="true"/>'
            . '</samlp:AuthnRequest>';

        $query = http_build_query([
            'SAMLRequest' => base64_encode(gzdeflate($xml)),
            'RelayState'  => $relayState,
        ]);

        $ssoUrl    = (string) config('saml.idp_sso_url');
        $separator = str_contains($ssoUrl, '?') ? '&' : '?';

        return [
            'url'        => $ssoUrl . $separator . $query,
            'request_id' => $requestId,
        ];
    }

    // ---------------------------------------------------------
    // Validering av SAMLResponse
    // ---------------------------------------------------------

    /**
     * Validera ett SAMLResponse (base64 från POST) och returnera uppgifterna i den.
     * Kastar RuntimeException om något inte stämmer.
     *
     * Kontrollerna av InResponseTo och återanvändning görs av anroparen mot databasen.
     *
     * @return array{name_id:string, attributes:array, in_response_to:?string, assertion_id:string, expires_at:int}
     */
    public static function validateResponse(string $samlResponse, ?int $now = null): array
    {
        $now = $now ?? time();
        $xml = base64_decode($samlResponse, true);

        if ($xml === false || $xml === '') {
            throw new RuntimeException('SAML-svaret kunde inte avkodas.');
        }

        $doc = self::loadXml($xml);
        $xp  = self::xpath($doc);

        $response = $doc->documentElement;

        if ($response->namespaceURI !== self::NS_SAMLP || $response->localName !== 'Response') {
            throw new RuntimeException('Svaret är inte ett SAML Response.');
        }

        // Status måste vara Success
        $status = $xp->evaluate('string(samlp:Status/samlp:StatusCode/@Value)', $response);

        if ($status !== 'urn:oasis:names:tc:SAML:2.0:status:Success') {
            throw new RuntimeException('Inloggningen nekades av identitetsleverantören (' . $status . ').');
        }

        if ($xp->query('//saml:EncryptedAssertion')->length > 0) {
            throw new RuntimeException('Krypterade assertions stöds inte. Stäng av kryptering hos IdP:n.');
        }

        // Exakt en Assertion, som direkt barn till Response
        $assertions = $xp->query('//saml:Assertion');

        if ($assertions->length !== 1 || $assertions->item(0)->parentNode !== $response) {
            throw new RuntimeException('Svaret måste innehålla exakt en assertion.');
        }

        $destination = $response->getAttribute('Destination');

        if ($destination !== '' && $destination !== self::acsUrl()) {
            throw new RuntimeException('Svaret är adresserat till fel mottagare.');
        }

        $cert = self::idpCertificate();

        // Kontrollera signaturer. Minst Assertion eller Response måste vara signerad.
        $assertion         = $assertions->item(0);
        $assertionVerified = self::verifySignedElement($assertion, $cert);
        $responseVerified  = self::verifySignedElement($response, $cert);

        if (!$assertionVerified && !$responseVerified) {
            throw new RuntimeException('SAML-svaret är inte signerat.');
        }

        // Issuer
        $issuer = trim($xp->evaluate('string(saml:Issuer)', $assertion));

        if ($issuer !== (string) config('saml.idp_entity_id')) {
            throw new RuntimeException('Okänd utfärdare: ' . $issuer);
        }

        // Tidsvillkor och målgrupp
        self::checkConditions($xp, $assertion, $now);

        // SubjectConfirmation (Bearer)
        $confirmation = $xp->query(
            'saml:Subject/saml:SubjectConfirmation[@Method="urn:oasis:names:tc:SAML:2.0:cm:bearer"]/saml:SubjectConfirmationData',
            $assertion
        )->item(0);

        if (!$confirmation instanceof DOMElement) {
            throw new RuntimeException('Bearer-bekräftelse saknas.');
        }

        if ($confirmation->getAttribute('Recipient') !== self::acsUrl()) {
            throw new RuntimeException('Fel Recipient i assertion.');
        }

        $notOnOrAfter = self::parseTime($confirmation->getAttribute('NotOnOrAfter'));

        if ($notOnOrAfter === null || $now >= $notOnOrAfter + self::CLOCK_SKEW) {
            throw new RuntimeException('Assertion har gått ut.');
        }

        $inResponseTo = $confirmation->getAttribute('InResponseTo') ?: $response->getAttribute('InResponseTo');

        // NameID och attribut
        $nameId = trim($xp->evaluate('string(saml:Subject/saml:NameID)', $assertion));

        $attributes = [];

        foreach ($xp->query('saml:AttributeStatement/saml:Attribute', $assertion) as $attribute) {
            $name = $attribute->getAttribute('Name');

            foreach ($xp->query('saml:AttributeValue', $attribute) as $value) {
                $attributes[$name][] = trim($value->textContent);
            }
        }

        $assertionId = $assertion->getAttribute('ID');

        if ($assertionId === '') {
            throw new RuntimeException('Assertion saknar ID.');
        }

        return [
            'name_id'        => $nameId,
            'attributes'     => $attributes,
            'in_response_to' => $inResponseTo !== '' ? $inResponseTo : null,
            'assertion_id'   => $assertionId,
            'expires_at'     => $notOnOrAfter,
        ];
    }

    /**
     * Hämta e-post och namn ur attributen enligt konfigurationen.
     *
     * @return array{email:string, name:string}
     */
    public static function mapUser(array $result): array
    {
        $email = self::firstAttribute($result['attributes'], (array) config('saml.attr_email', []));
        $name  = self::firstAttribute($result['attributes'], (array) config('saml.attr_name', []));

        if ($email === '' && filter_var($result['name_id'], FILTER_VALIDATE_EMAIL)) {
            $email = $result['name_id'];
        }

        return [
            'email' => mb_strtolower($email),
            'name'  => $name !== '' ? $name : $email,
        ];
    }

    private static function firstAttribute(array $attributes, array $names): string
    {
        foreach ($names as $name) {
            if (!empty($attributes[$name][0])) {
                return (string) $attributes[$name][0];
            }
        }

        return '';
    }

    // ---------------------------------------------------------
    // Signaturkontroll
    // ---------------------------------------------------------

    /**
     * Verifiera en enveloped signatur som är direkt barn till $element och
     * som refererar till just $element. Returnerar false om ingen signatur finns,
     * kastar fel om signaturen finns men är ogiltig.
     */
    private static function verifySignedElement(DOMElement $element, string $certPem): bool
    {
        $signature = null;

        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMElement && $child->namespaceURI === self::NS_DS && $child->localName === 'Signature') {
                if ($signature !== null) {
                    throw new RuntimeException('Flera signaturer på samma element.');
                }
                $signature = $child;
            }
        }

        if ($signature === null) {
            return false;
        }

        $xp         = self::xpath($element->ownerDocument);
        $signedInfo = $xp->query('ds:SignedInfo', $signature)->item(0);

        if (!$signedInfo instanceof DOMElement) {
            throw new RuntimeException('SignedInfo saknas.');
        }

        // Kanonisering av SignedInfo
        $c14nMethod = $xp->evaluate('string(ds:CanonicalizationMethod/@Algorithm)', $signedInfo);

        if (!in_array($c14nMethod, [self::C14N_EXCL, self::C14N_EXCL_COMMENT], true)) {
            throw new RuntimeException('Kanoniseringsmetoden stöds inte: ' . $c14nMethod);
        }

        // Signaturalgoritm
        $sigMethod = $xp->evaluate('string(ds:SignatureMethod/@Algorithm)', $signedInfo);

        if (!isset(self::SIGNATURE_ALGOS[$sigMethod])) {
            throw new RuntimeException('Signaturalgoritmen stöds inte: ' . $sigMethod);
        }

        // Exakt en referens, och den ska peka på $element
        $references = $xp->query('ds:Reference', $signedInfo);

        if ($references->length !== 1) {
            throw new RuntimeException('Signaturen måste ha exakt en referens.');
        }

        $reference = $references->item(0);
        $uri       = $reference->getAttribute('URI');
        $elementId = $element->getAttribute('ID');

        if ($elementId === '' || $uri !== '#' . $elementId) {
            throw new RuntimeException('Signaturen refererar inte till det signerade elementet.');
        }

        // ID måste vara unikt i dokumentet (skydd mot wrapping)
        $sameId = $xp->query('//*[@ID="' . str_replace('"', '', $elementId) . '"]');

        if ($sameId->length !== 1) {
            throw new RuntimeException('ID förekommer flera gånger i svaret.');
        }

        // Transformer: enveloped-signature + exclusive c14n
        $prefixList = null;
        $withComments = false;

        foreach ($xp->query('ds:Transforms/ds:Transform', $reference) as $transform) {
            $algorithm = $transform->getAttribute('Algorithm');

            if ($algorithm === self::TRANSFORM_ENV) {
                continue;
            }

            if ($algorithm === self::C14N_EXCL || $algorithm === self::C14N_EXCL_COMMENT) {
                $withComments = $algorithm === self::C14N_EXCL_COMMENT;
                $prefixList   = self::inclusivePrefixes($transform);
                continue;
            }

            throw new RuntimeException('Transformen stöds inte: ' . $algorithm);
        }

        // Digest
        $digestMethod = $xp->evaluate('string(ds:DigestMethod/@Algorithm)', $reference);

        if (!isset(self::DIGEST_ALGOS[$digestMethod])) {
            throw new RuntimeException('Digest-algoritmen stöds inte: ' . $digestMethod);
        }

        $expectedDigest = base64_decode(trim($xp->evaluate('string(ds:DigestValue)', $reference)), true);

        // Kanonisera elementet utan signaturen, i en kopia av dokumentet
        $copy        = self::loadXml($element->ownerDocument->saveXML());
        $copyXp      = self::xpath($copy);
        $copyElement = $copyXp->query('//*[@ID="' . str_replace('"', '', $elementId) . '"]')->item(0);

        foreach ($copyElement->childNodes as $child) {
            if ($child instanceof DOMElement && $child->namespaceURI === self::NS_DS && $child->localName === 'Signature') {
                $copyElement->removeChild($child);
                break;
            }
        }

        $canonical = $copyElement->C14N(true, $withComments, null, $prefixList);
        $digest    = hash(self::DIGEST_ALGOS[$digestMethod], $canonical, true);

        if ($expectedDigest === false || !hash_equals($expectedDigest, $digest)) {
            throw new RuntimeException('Digest stämmer inte. Svaret kan ha ändrats.');
        }

        // Verifiera själva signaturen över SignedInfo
        $signedInfoC14n = $signedInfo->C14N(
            true,
            $c14nMethod === self::C14N_EXCL_COMMENT,
            null,
            self::inclusivePrefixes($xp->query('ds:CanonicalizationMethod', $signedInfo)->item(0))
        );

        $signatureValue = base64_decode(
            preg_replace('/\s+/', '', $xp->evaluate('string(ds:SignatureValue)', $signature)),
            true
        );

        if ($signatureValue === false) {
            throw new RuntimeException('Ogiltigt signaturvärde.');
        }

        $ok = openssl_verify($signedInfoC14n, $signatureValue, $certPem, self::SIGNATURE_ALGOS[$sigMethod]);

        if ($ok !== 1) {
            throw new RuntimeException('Signaturen är ogiltig eller gjord med fel certifikat.');
        }

        return true;
    }

    /**
     * Läs InclusiveNamespaces PrefixList från en Transform/CanonicalizationMethod.
     */
    private static function inclusivePrefixes(?DOMNode $node): ?array
    {
        if (!$node instanceof DOMElement) {
            return null;
        }

        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement && $child->localName === 'InclusiveNamespaces') {
                $list = trim($child->getAttribute('PrefixList'));

                return $list === '' ? null : preg_split('/\s+/', $list);
            }
        }

        return null;
    }

    private static function checkConditions(DOMXPath $xp, DOMElement $assertion, int $now): void
    {
        $conditions = $xp->query('saml:Conditions', $assertion)->item(0);

        if (!$conditions instanceof DOMElement) {
            throw new RuntimeException('Villkor (Conditions) saknas.');
        }

        $notBefore = self::parseTime($conditions->getAttribute('NotBefore'));
        $notAfter  = self::parseTime($conditions->getAttribute('NotOnOrAfter'));

        if ($notBefore !== null && $now + self::CLOCK_SKEW < $notBefore) {
            throw new RuntimeException('Assertion är inte giltig ännu. Kontrollera serverns klocka.');
        }

        if ($notAfter !== null && $now >= $notAfter + self::CLOCK_SKEW) {
            throw new RuntimeException('Assertion har gått ut.');
        }

        $audiences = [];

        foreach ($xp->query('saml:AudienceRestriction/saml:Audience', $conditions) as $audience) {
            $audiences[] = trim($audience->textContent);
        }

        if (!in_array(self::spEntityId(), $audiences, true)) {
            throw new RuntimeException('Assertion är inte utfärdad för denna tjänst (Audience).');
        }
    }

    // ---------------------------------------------------------
    // Hjälpfunktioner
    // ---------------------------------------------------------

    /**
     * Läs XML säkert: inga DTD:er, inga externa entiteter, ingen nätverksåtkomst.
     */
    private static function loadXml(string $xml): DOMDocument
    {
        if (preg_match('/<!DOCTYPE/i', $xml)) {
            throw new RuntimeException('DTD är inte tillåtet i SAML-svar.');
        }

        $doc = new DOMDocument();
        $doc->preserveWhiteSpace = true;

        $previous = libxml_use_internal_errors(true);
        $loaded   = $doc->loadXML($xml, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (!$loaded || !$doc->documentElement) {
            throw new RuntimeException('SAML-svaret är inte giltig XML.');
        }

        return $doc;
    }

    private static function xpath(DOMDocument $doc): DOMXPath
    {
        $xp = new DOMXPath($doc);
        $xp->registerNamespace('samlp', self::NS_SAMLP);
        $xp->registerNamespace('saml', self::NS_SAML);
        $xp->registerNamespace('ds', self::NS_DS);

        return $xp;
    }

    private static function parseTime(string $value): ?int
    {
        if ($value === '') {
            return null;
        }

        $time = strtotime($value);

        return $time === false ? null : $time;
    }

    /**
     * IdP-certifikatet från config som PEM (accepterar PEM eller ren base64).
     */
    public static function idpCertificate(): string
    {
        $raw = (string) config('saml.idp_x509_cert', '');
        $b64 = preg_replace('/-----[^-]+-----|\s+/', '', $raw);

        if ($b64 === '') {
            throw new RuntimeException('IdP-certifikat saknas i config.php.');
        }

        return "-----BEGIN CERTIFICATE-----\n" . chunk_split($b64, 64, "\n") . "-----END CERTIFICATE-----\n";
    }

    /**
     * SP-metadata som IdP:n kan importera.
     */
    public static function metadataXml(): string
    {
        $entityId = htmlspecialchars(self::spEntityId(), ENT_XML1);
        $acs      = htmlspecialchars(self::acsUrl(), ENT_XML1);

        return <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<md:EntityDescriptor xmlns:md="urn:oasis:names:tc:SAML:2.0:metadata" entityID="{$entityId}">
    <md:SPSSODescriptor AuthnRequestsSigned="false" WantAssertionsSigned="true"
                        protocolSupportEnumeration="urn:oasis:names:tc:SAML:2.0:protocol">
        <md:NameIDFormat>urn:oasis:names:tc:SAML:1.1:nameid-format:emailAddress</md:NameIDFormat>
        <md:AssertionConsumerService Binding="urn:oasis:names:tc:SAML:2.0:bindings:HTTP-POST"
                                     Location="{$acs}" index="0" isDefault="true"/>
    </md:SPSSODescriptor>
</md:EntityDescriptor>
XML;
    }
}
