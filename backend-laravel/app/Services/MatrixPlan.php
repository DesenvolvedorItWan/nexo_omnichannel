<?php

namespace App\Services;

use Illuminate\Support\Facades\Crypt;
use RuntimeException;

final class MatrixPlan
{
    public const TABLES = ['wa_setores', 'settings', 'wa_setor_membros', 'contacts', 'atendimento_protocolos', 'messages', 'media', 'nx_campaigns', 'itwan_meta_drafts'];

    public array $rows = [];

    public array $source = [];

    public array $permissions = [];

    private array $refs = [];

    public string $position = 'manifest';

    public static function check(bool $ok): void
    {
        if (! $ok) {
            throw new RuntimeException('matrix.invalid');
        }
    }

    private function ref(string $kind, string $key): string
    {
        return $this->refs[$kind][$key] ?? throw new RuntimeException('matrix.reference');
    }

    private function put(string $table, string $key, array $data): void
    {
        self::check(! isset($this->rows[$table][$key]));
        $this->rows[$table][$key] = $data;
    }

    public function build(array $data, string $unit): void
    {
        $this->rows = array_fill_keys(self::TABLES, []);
        $this->source = $this->refs = $this->permissions = [];
        $spec = [
            'hours' => 'name slots exceptions', 'services' => 'name hours', 'permissions' => 'role', 'agents' => 'user permission service',
            'integrations' => 'name type service', 'contacts' => 'name phone created service',
            'protocols' => 'contact channel opened closed result', 'messages' => 'protocol sender body at',
            'media' => 'message filename base64 sha256', 'campaigns' => 'name description', 'hsm' => 'name category body examples',
        ];
        self::check(($data['format'] ?? null) === 'matrix-nexo-1' && ($data['scope'] ?? null) === $unit && ! array_diff(array_keys($data), ['format', 'scope', ...array_keys($spec)]));
        $groups = $connectors = $phones = [];
        foreach ($spec as $kind => $keys) {
            $list = $data[$kind] ?? null;
            self::check(is_array($list) && array_is_list($list));
            $this->source[$kind] = count($list);
            foreach ($list as $i => $r) {
                $this->position = $kind.':'.($i + 1);
                $fields = ['id', ...explode(' ', $keys)];
                self::check(is_array($r) && count($r) === count($fields) && ! array_diff($fields, array_keys($r)));
                foreach ($r as $k => $v) {
                    if (in_array($k, ['examples', 'slots', 'exceptions'], true)) {
                        self::check(is_array($v) && array_is_list($v));

                        continue;
                    }
                    self::check(is_string($v) && trim($v) !== '' && ! str_contains($v, "\0"));
                    if (in_array($k, ['opened', 'created', 'closed', 'at'], true)) {
                        $date = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $v);
                        self::check($date && $date->format('Y-m-d\TH:i:s\Z') === $v);
                    }
                }
                $key = $r['id'];
                self::check(! isset($this->refs[$kind][$key]));
                $id = 'mx_'.hash('sha256', json_encode([$unit, $kind, $key], JSON_THROW_ON_ERROR));
                $this->refs[$kind][$key] = $id;
                switch ($kind) {
                    case 'hours':
                        $groups[] = ['id' => $id] + ServiceClock::validate(['active' => false] + $r);
                        break;
                    case 'services':
                        $this->put('wa_setores', $id, ['id' => $id, 'nome' => $r['name'], 'ordem' => $i + 1]);
                        $this->put('settings', 'nx_service_'.$id, ['key' => 'nx_service_'.$id, 'value' => json_encode(['active' => false, 'balance' => false, 'shift' => $this->ref('hours', $r['hours'])], JSON_THROW_ON_ERROR)]);
                        break;
                    case 'permissions':
                        $this->refs[$kind][$key] = $r['role'];
                        break;
                    case 'agents':
                        $user = $r['user'];
                        self::check(! isset($this->permissions[$user]) && strlen($user) <= 96);
                        $this->permissions[$user] = $this->ref('permissions', $r['permission']);
                        $this->put('wa_setor_membros', $user, ['user_id' => $user, 'setor_id' => $this->ref('services', $r['service'])]);
                        $this->put('settings', 'itwan_agent_'.$user, ['key' => 'itwan_agent_'.$user, 'value' => '{"enabled":false,"balance":false}']);
                        break;
                    case 'integrations':
                        self::check(in_array($r['type'], ['cvcrm', 'sienge'], true));
                        $connectors[] = ['id' => $id, 'name' => $r['name'], 'type' => $r['type'], 'service' => $this->ref('services', $r['service']), 'active' => false, 'ref' => ''];
                        break;
                    case 'contacts':
                        $phone = AudienceFile::phone($r['phone']);
                        self::check($phone !== null && ! isset($phones[$phone]));
                        $phones[$phone] = true;
                        $this->put('contacts', $id, ['id' => $id, 'name' => $r['name'], 'phone' => $phone, 'created_at' => $r['created'], 'setor_id' => $this->ref('services', $r['service']), 'origin_source' => 'Matrix']);
                        break;
                    case 'protocols':
                        $c = $this->ref('contacts', $r['contact']);
                        self::check(in_array($r['channel'], ['whatsapp', 'webchat', 'instagram'], true) && $r['opened'] <= $r['closed'] && $r['opened'] >= $this->rows['contacts'][$c]['created_at']);
                        $this->put('atendimento_protocolos', $id, ['id' => $id, 'contact_id' => $c, 'channel_type' => $r['channel'], 'aberto_em' => $r['opened'], 'encerrado_em' => $r['closed'], 'resultado' => $r['result']]);
                        $this->rows['contacts'][$c]['finalizada_em'] = max($r['closed'], $this->rows['contacts'][$c]['finalizada_em'] ?? '');
                        break;
                    case 'messages':
                        $p = $this->rows['atendimento_protocolos'][$this->ref('protocols', $r['protocol'])];
                        self::check(in_array($r['sender'], ['human', 'client', 'bot'], true) && $p['aberto_em'] <= $r['at'] && $r['at'] <= $p['encerrado_em']);
                        $this->put('messages', $id, ['id' => $id, 'contact_id' => $p['contact_id'], 'protocolo_id' => $p['id'], 'channel_type' => $p['channel_type'], 'created_at' => $r['at'], 'body' => $r['body'], 'sender' => $r['sender'], 'meta_json' => '{}']);
                        break;
                    case 'media':
                        $m = $this->ref('messages', $r['message']);
                        $msg = $this->rows['messages'][$m];
                        $bytes = base64_decode($r['base64'], true);
                        self::check($bytes !== false && hash_equals(hash('sha256', $bytes), $r['sha256']) && preg_match('/^[a-zA-Z0-9_-]{1,100}\.(pdf|png|jpg|jpeg)$/iD', $r['filename']) === 1);
                        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
                        $ext = strtolower(pathinfo($r['filename'], PATHINFO_EXTENSION));
                        $kind = $ext === 'pdf' ? 'document' : 'image';
                        self::check(strlen($bytes) <= 6291456 && $mime === match ($ext) {
                            'pdf' => 'application/pdf','png' => 'image/png',default => 'image/jpeg'
                        });
                        Media::signature($mime, $bytes);
                        if ($kind === 'image') {
                            $size = @getimagesizefromstring($bytes);
                            self::check($size && $size['mime'] === $mime && $size[0] * $size[1] <= 24000000 && strlen($bytes) <= 5242880);
                        }
                        app(UploadScanner::class)->bytes($bytes);
                        $this->put('media', $id, ['id' => $id, 'message_id' => $m, 'contact_id' => $msg['contact_id'], 'protocol' => $msg['protocolo_id'], 'origin' => $msg['channel_type'], 'mime' => $mime, 'filename' => $r['filename'], 'payload' => $bytes, 'byte_size' => strlen($bytes)]);
                        $meta = json_decode($msg['meta_json'], true);
                        $meta['parts'][] = ['media' => $id, 'kind' => $kind, 'fileName' => $r['filename'], 'mime' => $mime, 'size' => strlen($bytes), 'mediaStatus' => 'ready'];
                        $this->rows['messages'][$m]['meta_json'] = json_encode($meta, JSON_THROW_ON_ERROR);
                        break;
                    case 'campaigns':
                        $this->put('nx_campaigns', $id, ['id' => $id, 'name' => $r['name'], 'description' => $r['description']]);
                        break;
                    case 'hsm':
                        $this->put('itwan_meta_drafts', $id, ['id' => $id, 'body' => json_encode(TemplateRules::normalize($r), JSON_THROW_ON_ERROR), 'revision' => 1, 'state' => 'DRAFT']);
                        break;
                }
            }
        }
        foreach (['itwan_work_hours' => $groups, 'itwan_connectors' => $connectors] as $key => $items) {
            if ($items) {
                $this->put('settings', $key, ['key' => $key, 'value' => json_encode($items, JSON_THROW_ON_ERROR)]);
            }
        }
        self::check(array_sum($this->source) > 0 && ! array_diff(array_values($this->refs['permissions'] ?? []), $this->permissions));
        $this->position = 'destination';
    }

    public static function transform(string $table, array $row, bool $encrypt): array
    {
        $field = match ($table) {
            'settings' => 'value','media' => 'payload',default => null
        };
        if ($field) {
            $row[$field] = $encrypt ? Crypt::encryptString($row[$field]) : Crypt::decryptString($row[$field]);
        }

        return $row;
    }
}
