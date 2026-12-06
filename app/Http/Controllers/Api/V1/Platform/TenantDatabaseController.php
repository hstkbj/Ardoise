<?php

namespace App\Http\Controllers\Api\V1\Platform;

use App\Http\Controllers\Controller;
use App\Models\Central\Tenant;
use App\Tenancy\TenantManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;
use ZipArchive;

/**
 * Explorateur de la base de données d'une école, réservé au super admin :
 * liste des tables, parcours paginé et export (CSV d'une table ou archive ZIP de toute la base).
 *
 * Les secrets ne sortent jamais : mots de passe, jetons, codes d'accès et secrets 2FA sont masqués,
 * et les tables techniques (sessions, cache, jetons…) sont exclues.
 */
class TenantDatabaseController extends Controller
{
    /** Tables techniques : sans intérêt métier, ou qui ne contiennent que des secrets. */
    public const HIDDEN_TABLES = ['sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'password_reset_tokens', 'personal_access_tokens', 'push_tokens'];

    public const SECRET_COLUMNS = '/(password|remember_token|secret|recovery|access_code$|api_key|^token$|_token$)/i';

    public function __construct(protected TenantManager $tenancy) {}

    public function tables(Request $request, Tenant $tenant): JsonResponse
    {
        $this->audit($request, $tenant, null, 'tables');

        $tables = $this->inTenant($tenant, function () {
            return collect($this->tableNames())->map(fn (string $t) => [
                'name' => $t,
                'rows' => DB::connection('tenant')->table($t)->count(),
                'columns' => count(Schema::connection('tenant')->getColumnListing($t)),
            ])->values()->all();
        });

        return response()->json(['data' => $tables, 'meta' => ['tenant' => $tenant->name]]);
    }

    public function rows(Request $request, Tenant $tenant, string $table): JsonResponse
    {
        $params = $request->validate([
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'q' => ['nullable', 'string', 'max:100'],
        ]);
        $this->audit($request, $tenant, $table, 'rows');

        $result = $this->inTenant($tenant, function () use ($table, $params) {
            $this->assertTable($table);
            $schema = Schema::connection('tenant');
            $columns = $schema->getColumns($table);
            $names = array_column($columns, 'name');
            $db = DB::connection('tenant');
            $query = $db->table($table);

            if (($q = trim((string) ($params['q'] ?? ''))) !== '') {
                $cast = $db->getDriverName() === 'mysql' ? 'CHAR' : 'TEXT';
                $query->where(function ($w) use ($names, $db, $q, $cast) {
                    foreach ($names as $name) {
                        $w->orWhereRaw('CAST('.$db->getQueryGrammar()->wrap($name).' AS '.$cast.') LIKE ?', ['%'.addcslashes($q, '%_').'%']);
                    }
                });
            }

            $total = (clone $query)->count();
            $perPage = (int) ($params['per_page'] ?? 50);
            $page = (int) ($params['page'] ?? 1);
            $query->orderBy(in_array('id', $names, true) ? 'id' : $names[0], 'desc');

            return [
                'columns' => array_map(fn ($c) => ['name' => $c['name'], 'type' => $c['type_name'] ?? $c['type'] ?? ''], $columns),
                'rows' => $query->forPage($page, $perPage)->get()->map(fn ($row) => $this->presentRow((array) $row, 300))->all(),
                'meta' => ['total' => $total, 'page' => $page, 'per_page' => $perPage, 'last_page' => max(1, (int) ceil($total / $perPage))],
            ];
        });

        return response()->json(['data' => ['columns' => $result['columns'], 'rows' => $result['rows']], 'meta' => $result['meta']]);
    }

    /** Export CSV d'une table (UTF-8 avec BOM, ouvrable dans Excel). */
    public function exportTable(Request $request, Tenant $tenant, string $table): StreamedResponse
    {
        $this->audit($request, $tenant, $table, 'export-table');
        $this->inTenant($tenant, fn () => $this->assertTable($table));

        return response()->streamDownload(function () use ($tenant, $table) {
            $this->inTenant($tenant, function () use ($table) {
                $out = fopen('php://output', 'w');
                $this->writeCsv($out, $table);
                fclose($out);
            });
        }, "{$tenant->code}-{$table}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Archive ZIP : un CSV par table. */
    public function exportAll(Request $request, Tenant $tenant)
    {
        $this->audit($request, $tenant, null, 'export-all');
        $path = tempnam(sys_get_temp_dir(), 'ardoise-db-');
        $zip = new ZipArchive;
        abort_unless($zip->open($path, ZipArchive::OVERWRITE) === true, 500, 'Archive impossible à créer.');
        $files = [];

        try {
            $this->inTenant($tenant, function () use ($zip, &$files) {
                foreach ($this->tableNames() as $table) {
                    $file = tempnam(sys_get_temp_dir(), 'ardoise-csv-');
                    $handle = fopen($file, 'w');
                    $this->writeCsv($handle, $table);
                    fclose($handle);
                    $zip->addFile($file, "{$table}.csv");
                    $files[] = $file;
                }
            });

            $zip->addFromString('LISEZMOI.txt', "Export de la base de {$tenant->name} le ".now()->format('d/m/Y H:i').".\nUn fichier CSV par table (UTF-8).\nLes mots de passe, jetons, codes d'accès et secrets sont masqués ; les tables techniques sont exclues.\n");
            $zip->close();
        } finally {
            foreach ($files as $file) {
                @unlink($file);
            }
        }

        return response()->download($path, "{$tenant->code}-base-de-donnees-".now()->format('Ymd').'.zip')->deleteFileAfterSend(true);
    }

    // ── Aides ───────────────────────────────────────────────────────────────

    /** @return array<int, string> */
    protected function tableNames(): array
    {
        $names = array_column(Schema::connection('tenant')->getTables(), 'name');

        return array_values(array_filter($names, fn ($n) => ! in_array($n, self::HIDDEN_TABLES, true)));
    }

    protected function assertTable(string $table): void
    {
        abort_unless(in_array($table, $this->tableNames(), true), 404, 'Table inconnue.');
    }

    /** @param  resource  $handle */
    protected function writeCsv($handle, string $table): void
    {
        fwrite($handle, "\xEF\xBB\xBF");
        $names = Schema::connection('tenant')->getColumnListing($table);
        fputcsv($handle, $names, ';');

        DB::connection('tenant')->table($table)->orderBy($names[0])->lazy(500)->each(
            fn ($row) => fputcsv($handle, array_values($this->presentRow((array) $row)), ';')
        );
    }

    /** Masque les secrets, remplace le binaire et tronque les longs textes (si $limit). */
    protected function presentRow(array $row, ?int $limit = null): array
    {
        foreach ($row as $column => $value) {
            if ($value === null) {
                continue;
            }

            if (preg_match(self::SECRET_COLUMNS, (string) $column)) {
                $row[$column] = '[masqué]';
            } elseif (is_resource($value) || (is_string($value) && ! mb_check_encoding($value, 'UTF-8'))) {
                $row[$column] = '[binaire]';
            } elseif ($limit && is_string($value) && mb_strlen($value) > $limit) {
                $row[$column] = mb_substr($value, 0, $limit).'…';
            }
        }

        return $row;
    }

    protected function inTenant(Tenant $tenant, callable $callback): mixed
    {
        try {
            return $this->tenancy->run($tenant, $callback);
        } catch (Throwable $e) {
            if ($e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) {
                throw $e;
            }

            report($e);
            abort(422, 'Base de données de l’école inaccessible.');
        }
    }

    protected function audit(Request $request, Tenant $tenant, ?string $table, string $action): void
    {
        Log::notice('platform.tenant_database', ['admin_id' => $request->user('platform')?->id, 'tenant' => $tenant->code, 'table' => $table, 'action' => $action]);
    }
}
