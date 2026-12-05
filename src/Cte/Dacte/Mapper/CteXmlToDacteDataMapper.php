<?php

namespace BetoCampoy\Champs\Fiscal\Cte\Dacte\Mapper;

use BetoCampoy\Champs\Fiscal\Cte\Dacte\Dto\DacteComponentData;
use BetoCampoy\Champs\Fiscal\Cte\Dacte\Dto\DacteData;
use BetoCampoy\Champs\Fiscal\Cte\Dacte\Dto\DacteDocumentData;
use BetoCampoy\Champs\Fiscal\Cte\Dacte\Dto\DactePartyData;
use BetoCampoy\Champs\Fiscal\Cte\Dacte\Dto\DacteQuantityData;
use BetoCampoy\Champs\Fiscal\Dce\Dace\Contract\DaceBarcodeGeneratorInterface;
use BetoCampoy\Champs\Fiscal\Dce\Dace\Contract\DaceQrCodeGeneratorInterface;
use BetoCampoy\Champs\Fiscal\Dce\Dace\Service\EndroidDaceQrCodeGenerator;
use BetoCampoy\Champs\Fiscal\Dce\Dace\Service\PicqerDaceBarcodeGenerator;
use DateTimeImmutable;
use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;
use Throwable;

/**
 * Converte o XML autorizado do CT-e (cteProc 4.00, ou só o <CTe>) em DacteData, para gerar o DACTE
 * localmente (template @ChampsFiscal/cte/dacte/full_a4.html.twig), no molde do DANFSe local.
 */
final class CteXmlToDacteDataMapper
{
    private const NS = 'http://www.portalfiscal.inf.br/cte';

    private const CTE_TYPE = [
        '0' => 'Normal',
        '1' => 'Complemento de valores',
        '2' => 'Anulação',
        '3' => 'Substituto',
    ];

    private const SERVICE_TYPE = [
        '0' => 'Normal',
        '1' => 'Subcontratação',
        '2' => 'Redespacho',
        '3' => 'Redespacho intermediário',
        '4' => 'Serviço vinculado a multimodal',
    ];

    private const MODAL = [
        '01' => 'Rodoviário',
        '02' => 'Aéreo',
        '03' => 'Aquaviário',
        '04' => 'Ferroviário',
        '05' => 'Dutoviário',
        '06' => 'Multimodal',
    ];

    private const EMISSION_TYPE = [
        '1' => 'Normal',
        '3' => 'Regime especial NFF',
        '4' => 'EPEC pela SVC',
        '5' => 'Contingência FS-DA',
        '7' => 'Autorização pela SVC-RS',
        '8' => 'Autorização pela SVC-SP',
    ];

    private const TAKER_ROLE = [
        '0' => 'Remetente',
        '1' => 'Expedidor',
        '2' => 'Recebedor',
        '3' => 'Destinatário',
        '4' => 'Outros',
    ];

    private const UNIT = [
        '00' => 'M3',
        '01' => 'KG',
        '02' => 'TON',
        '03' => 'UNIDADE',
        '04' => 'LITROS',
        '05' => 'MMBTU',
    ];

    private const CST = [
        '00' => 'Tributação normal do ICMS',
        '20' => 'Tributação com redução de BC do ICMS',
        '40' => 'ICMS isenção',
        '41' => 'ICMS não tributada',
        '51' => 'ICMS diferido',
        '60' => 'ICMS cobrado por substituição tributária',
        '90' => 'ICMS outros',
    ];

    private const OTHER_DOCUMENT = [
        '00' => 'Declaração',
        '10' => 'Dutoviário',
        '59' => 'CF-e SAT',
        '65' => 'NFC-e',
        '99' => 'Outros',
    ];

    private DOMXPath $xpath;

    public function __construct(
        private readonly ?DaceQrCodeGeneratorInterface $qrCodeGenerator = new EndroidDaceQrCodeGenerator(size: 200, margin: 4),
        private readonly ?DaceBarcodeGeneratorInterface $barcodeGenerator = new PicqerDaceBarcodeGenerator(width: 600, height: 60),
    ) {
    }

    public function map(string $xml): DacteData
    {
        if (trim($xml) === '') {
            throw new RuntimeException('XML do CT-e vazio. Não é possível gerar o DACTE.');
        }

        $dom = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $loaded = $dom->loadXML($xml);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (!$loaded) {
            throw new RuntimeException('XML do CT-e inválido. Não é possível gerar o DACTE.');
        }

        $this->xpath = new DOMXPath($dom);
        $this->xpath->registerNamespace('c', self::NS);

        $inf = $this->element('//c:infCte');
        $ide = $inf ? $this->element('c:ide', $inf) : null;
        $emit = $inf ? $this->element('c:emit', $inf) : null;

        if (!$inf || !$ide || !$emit) {
            throw new RuntimeException('Estrutura do CT-e não reconhecida (infCte/ide/emit ausentes).');
        }

        $accessKey = preg_replace('/\D/', '', (string) $inf->getAttribute('Id')) ?? '';
        $protocol = $this->element('//c:protCTe/c:infProt');
        if ($accessKey === '' && $protocol) {
            $accessKey = (string) $this->text('c:chCTe', $protocol);
        }

        $sender = $this->party($this->element('c:rem', $inf), 'c:enderReme');
        $shipper = $this->party($this->element('c:exped', $inf), 'c:enderExped');
        $receiver = $this->party($this->element('c:receb', $inf), 'c:enderReceb');
        $recipient = $this->party($this->element('c:dest', $inf), 'c:enderDest');

        [$taker, $takerCode] = $this->taker($ide, [
            '0' => $sender,
            '1' => $shipper,
            '2' => $receiver,
            '3' => $recipient,
        ]);

        $norm = $this->element('c:infCTeNorm', $inf);
        $cargo = $norm ? $this->element('c:infCarga', $norm) : null;
        $vPrest = $this->element('c:vPrest', $inf);
        $imp = $this->element('c:imp', $inf);
        [$taxSituation, $taxBase, $taxRate, $taxValue, $taxReduction, $taxSt] = $this->tax($imp);
        $compl = $this->element('c:compl', $inf);

        $qrCodeUrl = $this->text('//c:infCTeSupl/c:qrCodCTe', null);

        return new DacteData(
            accessKey: $accessKey,
            production: $this->text('c:tpAmb', $ide) !== '2',
            model: $this->text('c:mod', $ide),
            series: $this->text('c:serie', $ide),
            number: $this->text('c:nCT', $ide),
            issuedAt: $this->date($this->text('c:dhEmi', $ide), 'd/m/Y H:i:s'),
            cfop: $this->text('c:CFOP', $ide),
            operationNature: $this->text('c:natOp', $ide),
            cteType: $this->label(self::CTE_TYPE, $this->text('c:tpCTe', $ide)),
            serviceType: $this->label(self::SERVICE_TYPE, $this->text('c:tpServ', $ide)),
            modal: $this->label(self::MODAL, $this->text('c:modal', $ide)),
            emissionType: $this->label(self::EMISSION_TYPE, $this->text('c:tpEmis', $ide)),
            protocol: $protocol ? $this->joinNonEmpty([
                $this->text('c:nProt', $protocol),
                $this->date($this->text('c:dhRecbto', $protocol), 'd/m/Y H:i:s'),
            ], ' - ') : null,
            startLocation: $this->joinNonEmpty([$this->text('c:xMunIni', $ide), $this->text('c:UFIni', $ide)], ' - '),
            endLocation: $this->joinNonEmpty([$this->text('c:xMunFim', $ide), $this->text('c:UFFim', $ide)], ' - '),
            referencedKey: $this->formatKey(
                $this->text('c:infCteComp/c:chCTe', $inf)
                ?? ($norm ? $this->text('c:infCteSub/c:chCte', $norm) : null)
            ),
            issuer: $this->party($emit, 'c:enderEmit') ?? throw new RuntimeException('Emitente do CT-e ausente.'),
            sender: $sender,
            shipper: $shipper,
            receiver: $receiver,
            recipient: $recipient,
            taker: $taker,
            takerRole: $this->label(self::TAKER_ROLE, $takerCode),
            predominantProduct: $cargo ? $this->text('c:proPred', $cargo) : null,
            otherCharacteristics: $cargo ? $this->text('c:xOutCat', $cargo) : null,
            cargoValue: $cargo ? $this->number('c:vCarga', $cargo) : null,
            quantities: $cargo ? $this->quantities($cargo) : [],
            components: $vPrest ? $this->components($vPrest) : [],
            totalValue: $vPrest ? $this->number('c:vTPrest', $vPrest) : null,
            receivableValue: $vPrest ? $this->number('c:vRec', $vPrest) : null,
            taxSituation: $taxSituation,
            taxBase: $taxBase,
            taxRate: $taxRate,
            taxValue: $taxValue,
            taxBaseReduction: $taxReduction,
            taxStValue: $taxSt,
            approxTaxes: $imp ? $this->number('c:vTotTrib', $imp) : null,
            documents: $norm ? $this->documents($norm) : [],
            observations: $compl ? $this->text('c:xObs', $compl) : null,
            contributorObservations: $compl ? $this->contributorObservations($compl) : [],
            fiscalObservations: $this->joinNonEmpty([
                $imp ? $this->text('c:infAdFisco', $imp) : null,
                ...($compl ? $this->fiscoObservations($compl) : []),
            ], "\n"),
            rntrc: $norm ? $this->text('c:infModal/c:rodo/c:RNTRC', $norm) : null,
            deliveryDate: $compl ? $this->date($this->text('c:Entrega/*/c:dProg', $compl) ?? $this->text('c:Entrega/*/c:dIni', $compl), 'd/m/Y') : null,
            barcodeBase64: $this->generate($this->barcodeGenerator, $accessKey),
            qrCodeUrl: $qrCodeUrl,
            qrCodeBase64: $this->generate($this->qrCodeGenerator, $qrCodeUrl),
        );
    }

    /**
     * @param array<string, ?DactePartyData> $roles
     *
     * @return array{0: ?DactePartyData, 1: ?string}
     */
    private function taker(DOMElement $ide, array $roles): array
    {
        $toma4 = $this->element('c:toma4', $ide);
        if ($toma4) {
            return [$this->party($toma4, 'c:enderToma'), '4'];
        }
        $code = $this->text('c:toma3/c:toma', $ide) ?? $this->text('c:toma03/c:toma', $ide);

        return [$code !== null ? ($roles[$code] ?? null) : null, $code];
    }

    private function party(?DOMElement $node, string $addressPath): ?DactePartyData
    {
        if (!$node) {
            return null;
        }
        $address = $this->element($addressPath, $node);

        return new DactePartyData(
            name: $this->text('c:xNome', $node),
            tradeName: $this->text('c:xFant', $node),
            document: $this->formatDocument($this->text('c:CNPJ', $node) ?? $this->text('c:CPF', $node)),
            stateRegistration: $this->text('c:IE', $node),
            address: $address ? $this->joinNonEmpty([
                $this->joinNonEmpty([
                    $this->text('c:xLgr', $address),
                    $this->text('c:nro', $address),
                    $this->text('c:xCpl', $address),
                ], ', '),
                $this->text('c:xBairro', $address),
            ], ' - ') : null,
            city: $address ? $this->text('c:xMun', $address) : null,
            state: $address ? $this->text('c:UF', $address) : null,
            zipCode: $address ? $this->formatZipCode($this->text('c:CEP', $address)) : null,
            country: $address ? $this->text('c:xPais', $address) : null,
            phone: $this->formatPhone($this->text('c:fone', $node) ?? ($address ? $this->text('c:fone', $address) : null)),
            email: $this->text('c:email', $node),
        );
    }

    /** @return DacteQuantityData[] */
    private function quantities(DOMElement $cargo): array
    {
        $items = [];
        foreach ($this->xpath->query('c:infQ', $cargo) ?: [] as $q) {
            if (!$q instanceof DOMElement) {
                continue;
            }
            $unitCode = $this->text('c:cUnid', $q);
            $items[] = new DacteQuantityData(
                measure: $this->text('c:tpMed', $q),
                unit: $unitCode !== null ? (self::UNIT[$unitCode] ?? $unitCode) : '-',
                quantity: (float) $this->number('c:qCarga', $q),
            );
        }

        return $items;
    }

    /** @return DacteComponentData[] */
    private function components(DOMElement $vPrest): array
    {
        $items = [];
        foreach ($this->xpath->query('c:Comp', $vPrest) ?: [] as $comp) {
            if ($comp instanceof DOMElement) {
                $items[] = new DacteComponentData((string) $this->text('c:xNome', $comp), (float) $this->number('c:vComp', $comp));
            }
        }

        return $items;
    }

    /**
     * @return array{0: ?string, 1: ?float, 2: ?float, 3: ?float, 4: ?float, 5: ?float}
     */
    private function tax(?DOMElement $imp): array
    {
        $icms = $imp ? $this->element('c:ICMS/*', $imp) : null;
        if (!$icms) {
            return [null, null, null, null, null, null];
        }

        if ($icms->localName === 'ICMSSN') {
            return ['Simples Nacional', null, null, null, null, null];
        }

        $cst = $this->text('c:CST', $icms);
        $situation = $icms->localName === 'ICMSOutraUF'
            ? $this->joinNonEmpty([$cst, 'ICMS devido à UF de origem da prestação'], ' - ')
            : $this->joinNonEmpty([$cst, $cst !== null ? (self::CST[$cst] ?? null) : null], ' - ');

        return [
            $situation,
            $this->number('c:vBC', $icms) ?? $this->number('c:vBCOutraUF', $icms) ?? $this->number('c:vBCSTRet', $icms),
            $this->number('c:pICMS', $icms) ?? $this->number('c:pICMSOutraUF', $icms) ?? $this->number('c:pICMSSTRet', $icms),
            $this->number('c:vICMS', $icms) ?? $this->number('c:vICMSOutraUF', $icms),
            $this->number('c:pRedBC', $icms) ?? $this->number('c:pRedBCOutraUF', $icms),
            $this->number('c:vICMSSTRet', $icms),
        ];
    }

    /** @return DacteDocumentData[] */
    private function documents(DOMElement $norm): array
    {
        $items = [];
        foreach ($this->xpath->query('c:infDoc/*', $norm) ?: [] as $doc) {
            if (!$doc instanceof DOMElement) {
                continue;
            }
            switch ($doc->localName) {
                case 'infNFe':
                    $key = (string) $this->text('c:chave', $doc);
                    $items[] = new DacteDocumentData(
                        type: 'NF-e',
                        issuerDocument: strlen($key) === 44 ? $this->formatDocument(substr($key, 6, 14)) : null,
                        identification: $this->formatKey($key),
                        issuedAt: null,
                        value: null,
                    );
                    break;
                case 'infNF':
                    $items[] = new DacteDocumentData(
                        type: 'NF ' . ($this->text('c:mod', $doc) ?? ''),
                        issuerDocument: null,
                        identification: $this->joinNonEmpty([$this->text('c:serie', $doc), $this->text('c:nDoc', $doc)], ' / '),
                        issuedAt: $this->date($this->text('c:dEmi', $doc), 'd/m/Y'),
                        value: $this->number('c:vNF', $doc),
                    );
                    break;
                case 'infOutros':
                    $type = $this->text('c:tpDoc', $doc);
                    $items[] = new DacteDocumentData(
                        type: $this->text('c:descOutros', $doc) ?? ($type !== null ? (self::OTHER_DOCUMENT[$type] ?? $type) : 'Outros'),
                        issuerDocument: null,
                        identification: $this->text('c:nDoc', $doc),
                        issuedAt: $this->date($this->text('c:dEmi', $doc), 'd/m/Y'),
                        value: $this->number('c:vDocFisc', $doc),
                    );
                    break;
            }
        }

        return $items;
    }

    /** @return array<int, array{field: string, text: string}> */
    private function contributorObservations(DOMElement $compl): array
    {
        $items = [];
        foreach ($this->xpath->query('c:ObsCont', $compl) ?: [] as $obs) {
            if ($obs instanceof DOMElement) {
                $items[] = ['field' => $obs->getAttribute('xCampo'), 'text' => (string) $this->text('c:xTexto', $obs)];
            }
        }

        return $items;
    }

    /** @return array<int, string> */
    private function fiscoObservations(DOMElement $compl): array
    {
        $items = [];
        foreach ($this->xpath->query('c:ObsFisco', $compl) ?: [] as $obs) {
            if ($obs instanceof DOMElement) {
                $items[] = $obs->getAttribute('xCampo') . ': ' . $this->text('c:xTexto', $obs);
            }
        }

        return $items;
    }

    private function generate(DaceQrCodeGeneratorInterface|DaceBarcodeGeneratorInterface|null $generator, ?string $content): ?string
    {
        if ($generator === null || $content === null || $content === '') {
            return null;
        }

        try {
            return $generator->generateBase64($content);
        } catch (Throwable) {
            return null;
        }
    }

    private function element(string $path, ?DOMElement $context = null): ?DOMElement
    {
        $node = $this->xpath->query($path, $context)?->item(0);

        return $node instanceof DOMElement ? $node : null;
    }

    private function text(string $path, ?DOMElement $context): ?string
    {
        $node = $this->xpath->query($path, $context)?->item(0);
        $value = $node !== null ? trim((string) $node->textContent) : '';

        return $value !== '' ? $value : null;
    }

    private function number(string $path, ?DOMElement $context): ?float
    {
        $value = $this->text($path, $context);

        return $value !== null && is_numeric($value) ? (float) $value : null;
    }

    private function date(?string $value, string $format): ?string
    {
        if ($value === null) {
            return null;
        }

        try {
            return (new DateTimeImmutable($value))->format($format);
        } catch (Throwable) {
            return $value;
        }
    }

    /** @param array<string, string> $labels */
    private function label(array $labels, ?string $code): ?string
    {
        return $code === null ? null : ($labels[$code] ?? $code);
    }

    private function formatKey(?string $key): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $key) ?? '';

        return $digits !== '' ? trim(chunk_split($digits, 4, ' ')) : null;
    }

    private function formatDocument(?string $value): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $value);

        return match (strlen($digits)) {
            14 => preg_replace('/(\d{2})(\d{3})(\d{3})(\d{4})(\d{2})/', '$1.$2.$3/$4-$5', $digits),
            11 => preg_replace('/(\d{3})(\d{3})(\d{3})(\d{2})/', '$1.$2.$3-$4', $digits),
            0 => null,
            default => $value,
        };
    }

    private function formatZipCode(?string $value): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $value);

        return strlen($digits) === 8 ? substr($digits, 0, 5) . '-' . substr($digits, 5) : $value;
    }

    private function formatPhone(?string $value): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $value);

        return match (strlen($digits)) {
            10 => preg_replace('/(\d{2})(\d{4})(\d{4})/', '($1) $2-$3', $digits),
            11 => preg_replace('/(\d{2})(\d{5})(\d{4})/', '($1) $2-$3', $digits),
            0 => null,
            default => $value,
        };
    }

    /** @param array<int, string|null> $parts */
    private function joinNonEmpty(array $parts, string $glue): ?string
    {
        // "-" ou "." sozinhos (ex.: nro sem número no cadastro) não contam como parte
        $parts = array_filter($parts, static fn (?string $p) => $p !== null && trim($p, " -.") !== '');

        return $parts !== [] ? implode($glue, $parts) : null;
    }
}
