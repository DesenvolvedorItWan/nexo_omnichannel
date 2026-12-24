<?php

namespace App\Services;

use App\Services\Channels\ChannelCatalog;
use Illuminate\Support\Collection;

final class Marketing
{
    public function __construct(public Nexo $n) {}

    public static function phone(string $number): string
    {
        $digits = preg_replace('/\D/', '', $number);
        $national = preg_replace('/^55(?=\d{10,11}$)/', '', $digits);

        return preg_replace('/^(\d{2})9([6-9]\d{7})$/', '$1$2', $national);
    }

    public function record(string $phone, bool $allowed, string $source, string $actor): void
    {
        $this->n->table('marketing_choices')->lockForUpdate()->orderByDesc('id')->first();
        if ($allowed) {
            abort_if($this->n->table('marketing_choices')->where(['phone' => self::phone($phone), 'allowed' => 0])->exists(), 409, 'Descadastro protegido.');
        }
        $this->n->add('marketing_choices', ['id' => 1 + $this->n->table('marketing_choices')->max('id'), 'phone' => self::phone($phone),
            'allowed' => (int) $allowed, 'source' => $source, 'actor' => $actor, 'changed' => Nexo::now()]);
    }

    public function audience(string $service, ?string $contact = null, ?array $ids = null, ?int $page = null, string $query = '')
    {
        if ($ids !== null && count($ids) > 900) {
            $out = collect();
            foreach (array_chunk(array_unique($ids), 900) as $block) {
                $out = $out->union($this->audience($service, null, $block));
            }

            return $out;
        }
        $people = $this->n->table('contacts')->whereNull('cliente_id')->whereRaw('COALESCE(carteira_setor,setor_id)=?', [$service])
            ->when($contact !== null, fn ($q) => $q->where('id', $contact))
            ->when($ids !== null, fn ($q) => $q->whereIn('id', $ids))
            ->when($query !== '', fn ($q) => $q->where(function ($f) use ($query) {
                $s = '%'.$query.'%';
                $f->where('name', 'like', $s)->orWhere('phone', 'like', $s)->orWhere('origin_source', 'like', $s)->orWhere('stage', 'like', $s)->orWhereRaw('CAST(code AS VARCHAR(30)) = ?', [$query]);
            }))
            ->when($page !== null, fn ($q) => $q->whereRaw("phone NOT LIKE '%[^0-9]%' AND LEN(phone) BETWEEN 10 AND 15")->orderBy('code')->offset(($page - 1) * 100)->limit(101))
            ->get()->filter(fn ($p) => preg_match('/^\d{10,15}$/D', $p->phone));
        if ($people->isEmpty()) {
            return collect();
        }
        $choices = $this->n->table('marketing_choices')
            ->when($people->count() <= 900, fn ($q) => $q->whereIn('phone', $people->map(fn ($p) => self::phone($p->phone))->all()))
            ->orderBy('id')->get();
        $choices = $choices->where('allowed', 0)->keyBy('phone')->union($choices->keyBy('phone'));
        $interests = $this->n->table('estate_interests')
            ->when($people->count() <= 900, fn ($q) => $q->whereIn('contact', $people->pluck('id')))
            ->get()->groupBy('contact');

        return $people->map(function ($p) use ($choices, $interests) {
            $choice = $choices->get(self::phone($p->phone));

            return ['id' => $p->id, 'code' => (string) $p->code, 'name' => $p->name, 'phone' => $p->phone, 'origin' => $p->origin_source, 'stage' => $p->stage,
                'number' => $p->wa_numero_id, 'projects' => $interests->get($p->id, collect())->pluck('project')->all(),
                'consent' => $choice ? ['allowed' => (int) $choice->allowed, 'changed' => $choice->changed, 'source' => $choice->source] : null];
        })->keyBy('id');
    }

    public function numbers()
    {
        return (new ChannelCatalog($this->n))->lines()->where('ativo', 1)->values()->map(function ($line) {
            $catalog = $this->n->table('itwan_meta_catalog')->where(['number' => $line->id, 'config_version' => $line->atualizado_em])->first(['models', 'synced', 'phone']);
            $all = collect(json_decode($catalog->models ?? '[]', true))->where('language', 'pt_BR')->where('category', 'MARKETING');
            $models = $all->where('status', 'APPROVED')->where('simple', true)->filter(fn ($model) => TemplateRules::compatible($model))->values();

            return ['id' => $line->id, 'name' => $line->nome, 'models' => $models,
                'synced' => $catalog?->synced, 'official' => json_decode($catalog->phone ?? '{}', true)['name'] ?? null,
                'rejected' => $all->where('status', 'REJECTED')->pluck('name')->values()];
        });
    }

    public function template(array $d, bool $verify = true): array
    {
        abort_unless(is_string($d['model'] ?? null) && trim($d['model']) !== '' && is_string($d['number'] ?? null) && trim($d['number']) !== '' && is_string($d['body'] ?? null), 409, 'Modelo de campanha incompleto.');
        $line = $this->numbers()->firstWhere('id', $d['number']);
        $m = $line ? $line['models']->firstWhere('name', $d['model']) : null;
        abort_unless($m, 409, 'Sincronize o modelo aprovado para esta linha.');
        $m['asset'] = TemplateRules::approved($this->n, $m, $d, $verify);

        return $m;
    }

    public function eligible(?array $p, array $d): bool
    {
        return $p && ($p['consent']['allowed'] ?? 0) === 1 && (! $p['number'] || empty($d['number']) || $p['number'] === $d['number'])
            && (empty($d['project']) || in_array($d['project'], $p['projects'], true))
            && (empty($d['stage']) || $p['stage'] === $d['stage']) && (empty($d['origin']) || $p['origin'] === $d['origin']);
    }

    public function openContacts(): Collection
    {
        $open = $this->n->table('atendimento_protocolos')->whereNull('encerrado_em')->select('contact_id');
        $parents = $this->n->table('contacts')->whereIn('id', clone $open)->whereNotNull('cliente_id')->pluck('cliente_id');

        return $open->pluck('contact_id')->concat($parents)->flip();
    }

    public function open(string $id): bool
    {
        return $this->n->table('atendimento_protocolos')->whereNull('encerrado_em')->where(fn ($q) => $q->where('contact_id', $id)->orWhereIn('contact_id', $this->n->table('contacts')->where('cliente_id', $id)->select('id')))->exists();
    }
}
