<?php

namespace BetoCampoy\Champs\Fiscal\Cte\Dacte\Dto;

/**
 * Participante do CT-e (emitente, remetente, expedidor, recebedor, destinatário ou tomador) com
 * os textos já formatados para o DACTE.
 */
final class DactePartyData
{
    public function __construct(
        public readonly ?string $name,
        public readonly ?string $tradeName,
        public readonly ?string $document,        // CNPJ/CPF formatado
        public readonly ?string $stateRegistration,
        public readonly ?string $address,         // logradouro, número, complemento - bairro
        public readonly ?string $city,            // município
        public readonly ?string $state,           // UF
        public readonly ?string $zipCode,
        public readonly ?string $country,
        public readonly ?string $phone,
        public readonly ?string $email,
    ) {
    }

    public function getCityState(): ?string
    {
        $parts = array_filter([$this->city, $this->state], static fn (?string $p) => $p !== null && $p !== '');

        return $parts !== [] ? implode(' - ', $parts) : null;
    }
}
