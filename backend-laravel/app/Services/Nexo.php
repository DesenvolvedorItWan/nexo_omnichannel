<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class Nexo
{
    public function __construct(public readonly string $unit) {}

    public function table(string $table): Builder
    {
        return DB::table('nexo_'.$table)->where('scope_id', $this->unit);
    }

    public function put(string $table, array $where, array $values): void
    {
        $this->table($table)->updateOrInsert(['scope_id' => $this->unit] + $where, $values);
    }

    public function add(string $table, array $values): ?int
    {
        if (in_array($table, BusinessCode::TABLES, true)) {
            return BusinessCode::insert($this, $table, $values);
        }
        $this->table($table)->insert(['scope_id' => $this->unit] + $values);

        return null;
    }

    public function settings(string $key, mixed $default = []): mixed
    {
        $raw = $this->table('settings')->where('key', $key)->value('value');
        if ($raw === null) {
            return $default;
        }
        $plain = Crypt::decryptString($raw);
        $decoded = json_decode($plain, true);

        return json_last_error() === JSON_ERROR_NONE ? $decoded : $plain;
    }

    public function settingsMany(array $keys): array
    {
        $result = [];
        foreach (array_chunk(array_unique($keys), 900) as $part) {
            foreach ($this->table('settings')->whereIn('key', $part)->pluck('value', 'key') as $key => $value) {
                if ($value !== null) {
                    $result[$key] = json_decode(Crypt::decryptString($value), true, flags: JSON_THROW_ON_ERROR);
                }
            }
        }

        return $result;
    }

    public function save(string $key, mixed $value): void
    {
        $this->put('settings', ['key' => $key], ['value' => Crypt::encryptString(json_encode($value, JSON_THROW_ON_ERROR))]);
    }

    public static function id(string $prefix): string
    {
        return $prefix.'_'.Str::uuid();
    }

    public static function now(): string
    {
        return now()->utc()->format('Y-m-d\TH:i:s.v\Z');
    }

    public function config(object $line): array
    {
        if (isset($line->channel)) {
            abort_unless($line->channel->scope === $this->unit, 403);

            return $line->channel->config();
        }

        return json_decode(Crypt::decryptString($line->config_json), true, flags: JSON_THROW_ON_ERROR);
    }

    public function lines()
    {
        return $this->table('wa_numeros')->where('provedor', 'meta')->get();
    }

    public function company(): object
    {
        $company = DB::table('nexo_rede_unidades as u')->join('nexo_rede_empresas as e', 'u.empresa_id', '=', 'e.id')
            ->where('u.id', $this->unit)->where('u.status', 'ativa')->where('e.status', 'ativa')->select('e.*')->first();
        abort_unless($company, 403);

        return $company;
    }

    public function grants(string $user)
    {
        return $this->teamGrants([$user])->get($user, collect());
    }

    public function teamGrants(array $users)
    {
        $company = $this->company();

        return DB::table('nexo_rede_acessos as a')->join('nexo_rede_cargos as c', 'c.id', '=', 'a.cargo_id')
            ->whereIn('user_id', $users)->where(fn ($q) => $q->where(['tipo' => 'unidade', 'alvo_id' => $this->unit])
            ->orWhere(fn ($s) => $s->where(['tipo' => 'empresa', 'alvo_id' => $company->id])))
            ->get(['user_id', 'permissoes_json'])->groupBy('user_id')->map(fn ($rows) => $rows->flatMap(fn ($v) => json_decode($v->permissoes_json, true)['especiais'] ?? []));
    }
}
