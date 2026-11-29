<?php

namespace App\Support;

final class FinanceiroRubricaCatalog
{
    /*
     * Rubricas padrao.
     * Nao sao criadas automaticamente nesta fase.
     * O FIN.3 disponibilizara a inicializacao
     * idempotente e configuracao por tenant.
     */
    public const DEFAULTS = [
        ['codigo' => 'uber', 'nome' => 'Uber', 'natureza' => 'credito'],
        ['codigo' => 'bolt', 'nome' => 'Bolt', 'natureza' => 'credito'],
        ['codigo' => 'pop', 'nome' => 'POP', 'natureza' => 'credito'],
        ['codigo' => 'bonus_internos', 'nome' => 'Bónus internos', 'natureza' => 'credito'],
        ['codigo' => 'outros_creditos', 'nome' => 'Outros créditos', 'natureza' => 'credito'],
        ['codigo' => 'outras_entradas', 'nome' => 'Outras entradas', 'natureza' => 'credito'],

        ['codigo' => 'comissao', 'nome' => 'Comissão', 'natureza' => 'desconto'],
        ['codigo' => 'portagens', 'nome' => 'Portagens', 'natureza' => 'desconto'],
        ['codigo' => 'energia_eletrica', 'nome' => 'Energia elétrica', 'natureza' => 'desconto'],
        ['codigo' => 'gasoleo', 'nome' => 'Gasóleo', 'natureza' => 'desconto'],
        ['codigo' => 'gasolina', 'nome' => 'Gasolina', 'natureza' => 'desconto'],
        ['codigo' => 'manutencao_oficina', 'nome' => 'Manutenção/oficina', 'natureza' => 'desconto'],
        ['codigo' => 'multas', 'nome' => 'Multas', 'natureza' => 'desconto'],
        ['codigo' => 'taxas', 'nome' => 'Taxas', 'natureza' => 'desconto'],
        ['codigo' => 'adiantamentos', 'nome' => 'Adiantamentos', 'natureza' => 'desconto'],
        ['codigo' => 'aluguer_veiculo', 'nome' => 'Aluguer de viatura', 'natureza' => 'desconto'],
        ['codigo' => 'outros_descontos', 'nome' => 'Outros descontos', 'natureza' => 'desconto'],
        ['codigo' => 'ajustes', 'nome' => 'Ajustes e correções', 'natureza' => 'credito'],
    ];

    public static function defaults(): array
    {
        return self::DEFAULTS;
    }
}