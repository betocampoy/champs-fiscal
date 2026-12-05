<?php

namespace BetoCampoy\Champs\Fiscal\Cte\Dacte\Dto;

/** Componente do valor da prestação (vPrest/Comp). */
final class DacteComponentData
{
    public function __construct(
        public readonly string $name,
        public readonly float $value,
    ) {
    }
}
