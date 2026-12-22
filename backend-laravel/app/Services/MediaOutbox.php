<?php

namespace App\Services;

use App\Jobs\ReceiveMedia;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

final class MediaOutbox
{
    public static function stage(string $event, int $index, string $unit, string $id, string $binding, #[\SensitiveParameter] array $source): void
    {
        DB::table('nexo_media_outbox')->insert(['event_key' => $event, 'part' => $index, 'available' => time() + 60, 'payload' => Crypt::encryptString(json_encode([$unit, $id, $binding, $source], JSON_THROW_ON_ERROR))]);
    }

    public static function publish(string $event): void
    {
        Cache::lock('media-publish:'.$event, 90)->block(3, function () use ($event) {
            $rows = DB::table('nexo_media_outbox')->where('event_key', $event)->orderBy('part')->get();
            foreach ($rows as $row) {
                [$unit,$id,$binding,$source] = json_decode(Crypt::decryptString($row->payload), true, flags: JSON_THROW_ON_ERROR);
                Queue::pushOn('media', new ReceiveMedia($unit, $id, $binding, $row->part, $source));
                DB::table('nexo_media_outbox')->where(['event_key' => $event, 'part' => $row->part])->delete();
            }
        });
    }

    public static function recover(): void
    {
        $events = DB::table('nexo_media_outbox')->where('available', '<=', time())->orderBy('available')->limit(100)->pluck('event_key')->unique();
        foreach ($events as $event) {
            try {
                self::publish($event);
            } catch (\Throwable $e) {
                DB::table('nexo_media_outbox')->where('event_key', $event)->update(['available' => time() + 120]);
                logger()->error('nexo.media.publish_failed', ['type' => $e::class]);
            }
        }
    }
}
