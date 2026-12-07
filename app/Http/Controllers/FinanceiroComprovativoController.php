<?php

namespace App\Http\Controllers;

use App\Models\{AuditLog, Tenant, User};
use App\Services\{FinanceiroLiquidacaoService, PermissionService, TenantContext};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Crypt, DB, Schema};
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

final class FinanceiroComprovativoController extends Controller
{
    private const TABLE = 'financeiro_pagamento_comprovativos';
    private const LIMIT = 2097152;

    private const TYPES = [
        'application/pdf'=>'pdf',
        'image/jpeg'=>'jpg',
        'image/png'=>'png',
    ];

    public function __construct(
        private TenantContext $context,
        private FinanceiroLiquidacaoService $liquidacao,
        private PermissionService $permissions
    ) {}

    public function show(Request $r, string $obrigacaoId, string $pagamentoId): Response
    {
        return $this->executar($r, $obrigacaoId, $pagamentoId, 'show');
    }

    public function store(Request $r, string $obrigacaoId, string $pagamentoId): Response
    {
        return $this->executar($r, $obrigacaoId, $pagamentoId, 'store');
    }

    public function download(Request $r, string $obrigacaoId, string $pagamentoId): Response
    {
        return $this->executar($r, $obrigacaoId, $pagamentoId, 'download');
    }

    private function executar(Request $r, string $oid, string $pid, string $mode): Response
    {
        return DB::transaction(function () use ($r,$oid,$pid,$mode): Response {

            $write = $mode === 'store';

            $q = Tenant::query()->whereKey($this->context->requireId());
            $tenant = ($write ? $q->lockForUpdate() : $q->sharedLock())->firstOrFail();

            $user = User::query()->findOrFail($r->user()->id);

            $l = $this->liquidacao->consultar($tenant->id, $oid, $user);

            $pid = strtolower($pid);

            abort_unless(
                in_array($pid, array_column($l['pagamentos'],'id'), true),
                404
            );

            abort_unless(
                !$write || $this->permissions->allows(
                    $user,'financeiro','configurar',$tenant->id
                ),
                403
            );

            abort_unless(
                Schema::hasTable(self::TABLE) &&
                DB::table('migrations')->where(
                    'migration',
                    '2026_12_06_234001_create_financeiro_pagamento_comprovativos_table'
                )->exists(),
                503
            );

            $q = DB::table(self::TABLE)
                ->where('tenant_id',$tenant->id)
                ->where('pagamento_id',$pid);

            $columns = $mode === 'download'
                ? ['*']
                : ['id','mime','bytes','sha256','created_at'];

            $p = ($write ? $q->lockForUpdate() : $q->sharedLock())
                ->first($columns);

            if ($write) {

                if (array_diff(array_keys($r->all()),['ficheiro'])) {
                    $this->invalid('Campos não autorizados.');
                }

                $r->validate([
                    'ficheiro'=>['required','file','max:2048'],
                ]);

                $file = $r->file('ficheiro');

                $bytes = file_get_contents(
                    $file->getRealPath(),false,null,0,self::LIMIT+1
                );

                if (
                    !is_string($bytes) ||
                    strlen($bytes) < 1 ||
                    strlen($bytes)>self::LIMIT
                ) {
                    $this->invalid('Ficheiro inválido.');
                }

                $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);

                if (
                    !isset(self::TYPES[$mime]) ||
                    ($mime==='application/pdf' && !str_starts_with($bytes,'%PDF-')) ||
                    ($mime!=='application/pdf' &&
                        (@getimagesizefromstring($bytes)['mime'] ?? null)!==$mime)
                ) {
                    $this->invalid('Utilize PDF, PNG ou JPEG válido.');
                }

                $sha = hash('sha256',$bytes);

                if ($p) {
                    if (!hash_equals($p->sha256,$sha)) {
                        $this->invalid(
                            'Já existe um comprovativo. Não é permitida a substituição.'
                        );
                    }

                    return response()->json(['data'=>$this->meta($p)])
                        ->header('Cache-Control','private, no-store');
                }

                $id = (string) Str::uuid();

                abort_unless(DB::table(self::TABLE)->insert([
                    'id'=>$id,
                    'tenant_id'=>$tenant->id,
                    'pagamento_id'=>$pid,
                    'mime'=>$mime,
                    'bytes'=>strlen($bytes),
                    'sha256'=>$sha,
                    'conteudo_cifrado'=>Crypt::encryptString(base64_encode($bytes)),
                    'created_by'=>$user->id,
                    'created_at'=>now(),
                ]),503);

                $p = DB::table(self::TABLE)
                    ->where('tenant_id',$tenant->id)
                    ->where('id',$id)->first($columns);

                abort_unless(
                    $p &&
                    (new AuditLog())->getConnection()===DB::connection(),
                    503
                );

                $audit = AuditLog::query()->create([
                    'tenant_id'=>$tenant->id,
                    'actor_user_id'=>$user->id,
                    'actor_name'=>$user->name,
                    'actor_email'=>$user->email,
                    'module'=>'financeiro',
                    'action'=>'created',
                    'source'=>'web',
                    'auditable_type'=>'financeiro_comprovativo',
                    'auditable_id'=>$id,
                    'description'=>'Comprovativo de liquidação anexado.',
                    'new_values'=>$this->meta($p)+[
                        'pagamento_id'=>$pid,
                        'obrigacao_id'=>$l['obrigacao_id'],
                    ],
                ]);

                abort_unless($audit->wasRecentlyCreated,503);
            }

            if ($mode !== 'download') {
                return response()->json([
                    'data'=>$p ? $this->meta($p) : null,
                ])->header('Cache-Control','private, no-store');
            }

            abort_unless($p && isset(self::TYPES[$p->mime]),404);

            try {
                $bytes = base64_decode(
                    Crypt::decryptString($p->conteudo_cifrado),true
                );
            } catch (\Illuminate\Contracts\Encryption\DecryptException $e) {
                abort(503,'Comprovativo indisponível.');
            }

            abort_unless(
                is_string($bytes) &&
                strlen($bytes)===(int)$p->bytes &&
                hash_equals($p->sha256,hash('sha256',$bytes)),
                503
            );

            return response($bytes,200,[
                'Content-Type'=>$p->mime,
                'Content-Disposition'=>'attachment; filename="comprovativo-'.$pid.'.'.self::TYPES[$p->mime].'"',
                'Cache-Control'=>'private, no-store',
                'X-Content-Type-Options'=>'nosniff',
                'Content-Security-Policy'=>"default-src 'none'; sandbox",
            ]);
        });
    }

    private function meta(object $p): array
    {
        return [
            'id'=>$p->id,
            'mime'=>$p->mime,
            'bytes'=>(int)$p->bytes,
            'sha256'=>$p->sha256,
            'created_at'=>$p->created_at,
        ];
    }

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages([
            'ficheiro'=>$message,
        ]);
    }
}
