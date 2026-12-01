<?php

namespace App\Support;

class AgendaScope
{
    public const SCOPE_INTERNAL = 'internal';

    public const SCOPE_EXTERNAL = 'external';

    /**
     * Daftar scope yang tersedia beserta label tampilan.
     *
     * @return array<string, array{key: string, label: string}>
     */
    public static function scopes(): array
    {
        return [
            self::SCOPE_INTERNAL => ['key' => self::SCOPE_INTERNAL, 'label' => 'Rapat Internal'],
            self::SCOPE_EXTERNAL => ['key' => self::SCOPE_EXTERNAL, 'label' => 'Rapat Eksternal'],
        ];
    }

    public static function default(): string
    {
        $scope = (string) config('agenda.default_scope', self::SCOPE_INTERNAL);

        return in_array($scope, [self::SCOPE_INTERNAL, self::SCOPE_EXTERNAL], true)
            ? $scope
            : self::SCOPE_INTERNAL;
    }

    public static function label(string $scope): string
    {
        return $scope === self::SCOPE_EXTERNAL
            ? 'Rapat Eksternal'
            : 'Rapat Internal';
    }

    public static function other(string $scope): string
    {
        return $scope === self::SCOPE_EXTERNAL
            ? self::SCOPE_INTERNAL
            : self::SCOPE_EXTERNAL;
    }

    /**
     * Normalisasi nilai domain konfigurasi menjadi host (tanpa skema/port).
     */
    public static function normalizeHost(mixed $domain): ?string
    {
        if ($domain === null) {
            return null;
        }

        $value = trim((string) $domain);
        if ($value === '') {
            return null;
        }

        if (str_contains($value, '://')) {
            $host = parse_url($value, PHP_URL_HOST);
            if (is_string($host) && $host !== '') {
                $value = $host;
            }
        }

        // buang path/port bila ada
        $value = explode('/', $value, 2)[0];
        $value = preg_replace('/:\d+$/', '', $value) ?? $value;

        $value = strtolower(trim($value));

        return $value === '' ? null : $value;
    }

    /**
     * Tentukan scope tampilan agenda publik berdasarkan host request.
     *
     * - Domain eksternal  -> hanya agenda eksternal.
     * - Domain internal   -> semua agenda.
     * - Host tidak dikenal -> mengikuti default scope (internal = semua).
     *
     * Mengembalikan null bila semua agenda ditampilkan.
     */
    public static function fromHost(?string $host): ?string
    {
        $host = self::normalizeHost($host);

        $externalDomain = self::normalizeHost(config('agenda.external_domain'));
        if ($externalDomain !== null && $host === $externalDomain) {
            return self::SCOPE_EXTERNAL;
        }

        $internalDomain = self::normalizeHost(config('agenda.internal_domain'));
        if ($internalDomain !== null && $host === $internalDomain) {
            return null;
        }

        // host tidak dikenal / tidak terkonfigurasi
        return self::default() === self::SCOPE_EXTERNAL
            ? self::SCOPE_EXTERNAL
            : null;
    }
}