<?php

namespace App\Http;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class OpaqueIds
{
    public function encode(string $entity, mixed $id): mixed
    {
        if (! is_int($id) && ! (is_string($id) && ctype_digit($id))) {
            return $id;
        }

        $internalId = (int) $id;
        if ($internalId < 1) {
            return $id;
        }

        for ($attempt = 0; $attempt < 3; $attempt++) {
            DB::table('api_public_ids')->insertOrIgnore([
                'entity_type' => $entity,
                'entity_id' => $internalId,
                'public_id' => Str::lower(Str::random(20)),
            ]);
            $publicId = DB::table('api_public_ids')
                ->where('entity_type', $entity)
                ->where('entity_id', $internalId)
                ->value('public_id');
            if (is_string($publicId)) {
                return $publicId;
            }
        }

        throw new \RuntimeException("Unable to allocate public ID for {$entity}.");
    }

    public function decode(string $entity, mixed $publicId): ?int
    {
        if ($publicId === null || $publicId === '') {
            return null;
        }
        if (! is_string($publicId) || ! preg_match('/\A[a-z0-9]{20}\z/', $publicId)) {
            throw (new ModelNotFoundException)->setModel($entity, [(string) $publicId]);
        }

        $internalId = DB::table('api_public_ids')
            ->where('entity_type', $entity)
            ->where('public_id', $publicId)
            ->value('entity_id');
        if ($internalId === null) {
            throw (new ModelNotFoundException)->setModel($entity, [$publicId]);
        }

        return (int) $internalId;
    }

    public function decodeAny(mixed $publicId): int
    {
        if (! is_string($publicId) || ! preg_match('/\A[a-z0-9]{20}\z/', $publicId)) {
            throw (new ModelNotFoundException)->setModel('API entity', [(string) $publicId]);
        }

        $internalId = DB::table('api_public_ids')->where('public_id', $publicId)->value('entity_id');
        if ($internalId === null) {
            throw (new ModelNotFoundException)->setModel('API entity', [$publicId]);
        }

        return (int) $internalId;
    }
}
