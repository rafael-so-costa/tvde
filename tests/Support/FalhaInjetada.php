<?php

namespace Tests\Support;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Injeta falhas de escrita em PHP (SQLite e MariaDB), sem
 * CREATE TRIGGER nem DDL. Substitui os triggers RAISE(ABORT). Ver B22.
 */
final class FalhaInjetada
{
    private bool $ativa = true;

    private int $vistas = 0;

    /**
     * Faz falhar INSERTs na tabela com uma QueryException.
     *
     * @param  (callable(array<int, mixed>): bool)|null  $quando  recebe os bindings
     * @param  int|null  $nesima  so falha na N-esima ocorrencia que cumpre $quando
     */
    public static function aoInserir(
        string $tabela,
        ?callable $quando = null,
        ?int $nesima = null,
        string $mensagem = 'falha injetada',
    ): self {
        $falha = new self;
        $padrao = '/^\s*insert\s+(?:ignore\s+)?into\s+[`"]?'
            .preg_quote($tabela, '/').'[`"]?[\s(]/i';

        DB::beforeExecuting(function ($sql, $bindings, $conexao) use (
            $falha, $padrao, $quando, $nesima, $mensagem
        ) {
            if (! $falha->ativa || ! preg_match($padrao, $sql)) {
                return;
            }

            if ($quando !== null && ! $quando($bindings)) {
                return;
            }

            $falha->vistas++;

            if ($nesima !== null && $falha->vistas !== $nesima) {
                return;
            }

            throw new QueryException(
                $conexao->getName(),
                $sql,
                $bindings,
                new \PDOException($mensagem)
            );
        });

        return $falha;
    }

    public function desligar(): void
    {
        $this->ativa = false;
    }
}