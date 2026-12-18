<?php

namespace App\Services;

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
        $this->n->add('marketing_choices', ['id' => 1 + $this->n->table('marketing_choices')->max('id'), 'phone' => self::phone($phone),
            'allowed' => (int) $allowed, 'source' => $source, 'actor' => $actor, 'changed' => Nexo::now()]);
    }

    public function audience(string $service)
    {
        $choices = $this->n->table('marketing_choices')->orderBy('id')->get()->keyBy('phone');
        $interests = $this->n->table('estate_interests')->get()->groupBy('contact');

        return $this->n->table('contacts')->whereNull('cliente_id')->whereRaw('COALESCE(carteira_setor,setor_id)=?', [$service])
            ->get()->filter(fn ($p) => preg_match('/^\d{10,15}$/D', $p->phone))->map(function ($p) use ($choices, $interests) {
                $choice = $choices->get(self::phone($p->phone));

                return ['id' => $p->id, 'name' => $p->name, 'phone' => $p->phone, 'origin' => $p->origin_source, 'stage' => $p->stage,
                    'number' => $p->wa_numero_id, 'projects' => $interests->get($p->id, collect())->pluck('project')->all(),
                    'consent' => $choice ? ['allowed' => (int) $choice->allowed, 'changed' => $choice->changed, 'source' => $choice->source] : null];
            })->keyBy('id');
    }

    public function numbers()
    {
        return $this->n->lines()->where('ativo', 1)->values()->map(function ($line) {
            $raw = $this->n->table('itwan_meta_catalog')->where(['number' => $line->id, 'config_version' => $line->atualizado_em])->value('models');
            $models = collect(json_decode($raw ?? '[]', true))->where('status', 'APPROVED')->where('language', 'pt_BR')
                ->where('category', 'MARKETING')->where('simple', true)->filter(function ($m) {
                    preg_match_all('/\{\{(\d+)\}\}/', $m['body'], $matches);
                    foreach ($matches[1] as $i => $key) {
                        if ((int) $key !== $i + 1) {
                            return false;
                        }
                    }

                    return $m['body'] && ! preg_match('/[{}]/', preg_replace('/\{\{\d+\}\}/', '', $m['body']));
                })->values();

            return ['id' => $line->id, 'name' => $line->nome, 'models' => $models];
        });
    }

    public function template(array $d): array
    {
        $line = $this->numbers()->firstWhere('id', $d['number']);
        $m = $line ? $line['models']->firstWhere('name', $d['model']) : null;
        abort_unless($m && $m['body'] === $d['body'] && ($m['header'] ?? '') === ($d['header'] ?? '') && ($m['buttons'] ?? []) === ($d['buttons'] ?? []), 409, 'Sincronize e confira o modelo aprovado.');
        abort_if(! empty($m['header']) && (! filter_var($d['media'] ?? '', FILTER_VALIDATE_URL) || ! str_starts_with($d['media'], 'https://')), 422);
        abort_unless(substr_count($m['body'], '{{') === count($d['values']) && ! in_array(null, $d['values'], true), 422);

        return $m;
    }

    public function eligible(?array $p, array $d): bool
    {
        return $p && ($p['consent']['allowed'] ?? 0) === 1 && (! $p['number'] || empty($d['number']) || $p['number'] === $d['number'])
            && (empty($d['project']) || in_array($d['project'], $p['projects'], true))
            && (empty($d['stage']) || $p['stage'] === $d['stage']) && (empty($d['origin']) || $p['origin'] === $d['origin']);
    }

    public function open(string $id): bool
    {
        return $this->n->table('atendimento_protocolos')->where('contact_id', $id)->whereNull('encerrado_em')->exists();
    }
}
