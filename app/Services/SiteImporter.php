<?php

declare(strict_types=1);

namespace App\Services;

use App\Actions\GrantRecordTypeAbilitiesAction;
use App\Enums\MediaType;
use App\Integrations\IntegrationRegistry;
use App\Models\Media;
use App\Models\RecordType;
use App\Models\Settings;
use App\Models\Webhook;
use enshrined\svgSanitize\Sanitizer;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Fortify\Fortify;
use RuntimeException;
use Symfony\Component\Mime\MimeTypes;
use ZipArchive;

final class SiteImporter
{
    public static function current(): self
    {
        return new self;
    }

    /**
     * @return array{manifest: array<string, mixed>, problems: array<int, string>, tables: array<string, int>, media: array{expected: int, present: int, missing: array<int, string>}, accounts: bool, imported: bool}
     */
    public function inspect(string $path, bool $keepPrivateSettings = false): array
    {
        return $this->run($path, null, dryRun: true, keepPrivateSettings: $keepPrivateSettings);
    }

    /**
     * @return array{manifest: array<string, mixed>, problems: array<int, string>, tables: array<string, int>, media: array{expected: int, present: int, missing: array<int, string>}, accounts: bool, imported: bool}
     */
    public function import(string $path, ?int $ownerId, bool $keepPrivateSettings = false): array
    {
        return $this->run($path, $ownerId, dryRun: false, keepPrivateSettings: $keepPrivateSettings);
    }

    /**
     * @return array{manifest: array<string, mixed>, problems: array<int, string>, tables: array<string, int>, media: array{expected: int, present: int, missing: array<int, string>}, accounts: bool, imported: bool}
     */
    private function run(string $path, ?int $ownerId, bool $dryRun, bool $keepPrivateSettings = false): array
    {
        $zip = new ZipArchive;

        throw_if($zip->open($path) !== true, RuntimeException::class, "Unable to read the bundle at {$path}.");

        try {
            $manifest = $this->entry($zip, SiteBundle::MANIFEST_ENTRY);
            $site = $this->entry($zip, SiteBundle::SITE_ENTRY);

            $problems = SiteBundle::current()->incompatibilities($manifest);

            $accounts = is_array($site['users'] ?? null) && ! $keepPrivateSettings;

            $tables = [];
            foreach (SiteBundle::tables($accounts) as $table) {
                $tables[$table] = count(is_array($site[$table] ?? null) ? $site[$table] : []);
            }

            $audit = $this->auditMedia($zip, is_array($site['media'] ?? null) ? $site['media'] : []);
            $media = $audit['report'];

            if ($media['missing'] !== []) {
                $problems[] = __(':count media file(s) named in the bundle are not inside it.', [
                    'count' => (string) count($media['missing']),
                ]);
            }

            if ($audit['refused'] !== []) {
                $problems[] = __(':count media file(s) in the bundle aren’t a kind of file the media library accepts.', [
                    'count' => (string) count($audit['refused']),
                ]);
            }

            if ($dryRun || $problems !== []) {
                return ['manifest' => $manifest, 'problems' => $problems, 'tables' => $tables, 'media' => $media, 'accounts' => $accounts, 'imported' => false];
            }

            $this->replace($site, $ownerId, $keepPrivateSettings, $accounts);
            $this->restoreMedia($zip, $audit['sources']);
            $this->grantRecordTypeAbilities();
            $this->flushCaches();

            return ['manifest' => $manifest, 'problems' => [], 'tables' => $tables, 'media' => $media, 'accounts' => $accounts, 'imported' => true];
        } finally {
            $zip->close();
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function entry(ZipArchive $zip, string $name): array
    {
        $contents = $zip->getFromName($name);

        throw_if($contents === false, RuntimeException::class, "The bundle is missing {$name}.");

        $decoded = json_decode($contents, true);

        throw_unless(is_array($decoded), RuntimeException::class, "The bundle has an unreadable {$name}.");

        return $decoded;
    }

    /**
     * @param  array<int, mixed>  $media
     * @return array{report: array{expected: int, present: int, missing: array<int, string>}, sources: array<int, string>, refused: array<int, string>}
     */
    private function auditMedia(ZipArchive $zip, array $media): array
    {
        $sources = [];
        $missing = [];
        $refused = [];

        foreach ($media as $item) {
            $source = is_array($item) && is_string($item['source'] ?? null) ? $item['source'] : '';

            if ($source === '' || ! SiteBundle::isSafeRelativePath($source) || $zip->locateName($source) === false) {
                $missing[] = $source;

                continue;
            }

            if (! str_starts_with($source, 'media/') || $this->mimeTypesFor($source) === []) {
                $refused[] = $source;

                continue;
            }

            $sources[] = $source;
        }

        return [
            'report' => ['expected' => count($media), 'present' => count($sources), 'missing' => $missing],
            'sources' => $sources,
            'refused' => $refused,
        ];
    }

    /**
     * @return array<int, string>
     */
    private function mimeTypesFor(string $source): array
    {
        $extension = mb_strtolower(pathinfo($source, PATHINFO_EXTENSION));

        return array_values(array_filter(MimeTypes::getDefault()->getMimeTypes($extension), MediaType::allowsMimeType(...)));
    }

    /**
     * @param  array<string, mixed>  $site
     */
    private function replace(array $site, ?int $ownerId, bool $keepPrivateSettings, bool $accounts): void
    {
        DB::transaction(function () use ($site, $ownerId, $keepPrivateSettings, $accounts): void {
            $kept = $keepPrivateSettings
                ? DB::table('settings')->whereIn('key', IntegrationRegistry::unexportedKeys())->get()->map(fn (object $row): array => (array) $row)->all()
                : [];

            $tables = SiteBundle::tables($accounts);

            if ($accounts) {
                DB::table('sessions')->delete();
                DB::table('password_reset_tokens')->delete();
            } else {
                DB::table('revisions')->delete();
            }

            foreach (array_reverse($tables) as $table) {
                DB::table($table)->delete();
            }

            foreach ($tables as $table) {
                $rows = is_array($site[$table] ?? null) ? $site[$table] : [];

                $prepared = array_map(
                    fn (mixed $row): array => $this->prepareRow($table, is_array($row) ? $row : [], $ownerId, $accounts),
                    $rows,
                );

                if ($table === 'settings' && $keepPrivateSettings) {
                    $prepared = $this->withKeptSettings($prepared, $kept);
                }

                foreach (array_chunk($prepared, 200) as $chunk) {
                    DB::table($table)->insert($chunk);
                }
            }

            new DatabaseSequences()->reset(DB::connection(), $tables);
        });
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  list<array<string, mixed>>  $kept
     * @return list<array<string, mixed>>
     */
    private function withKeptSettings(array $rows, array $kept): array
    {
        $private = IntegrationRegistry::unexportedKeys();
        $rows = array_values(array_filter($rows, fn (array $row): bool => ! in_array($row['key'] ?? null, $private, true)));
        $next = max([0, ...array_map(fn (array $row): int => is_numeric($row['id'] ?? null) ? (int) $row['id'] : 0, $rows)]) + 1;

        foreach ($kept as $row) {
            $rows[] = [...$row, 'id' => $next++];
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function prepareRow(string $table, array $row, ?int $ownerId, bool $accounts): array
    {
        if (! $accounts) {
            foreach (SiteBundle::USERSTAMP_COLUMNS as $column) {
                if (array_key_exists($column, $row)) {
                    $row[$column] = $row[$column] === null ? null : $ownerId;
                }
            }
        }

        if ($table === 'users') {
            return $this->encryptedUser($row);
        }

        if ($table === 'webhooks') {
            $row['secret'] = Crypt::encryptString(is_string($row['secret'] ?? null) ? $row['secret'] : Webhook::generateSecret());

            return $row;
        }

        if ($table === 'record_types') {
            $row['fields'] = $this->normalizeFields($row['fields'] ?? null);
        }

        if ($table === 'blocks' && ($row['content'] ?? null) !== null) {
            $row['content'] = $this->sanitizedBlockContent((string) ($row['type'] ?? ''), $row['content']);
        }

        $key = (string) ($row['key'] ?? '');

        if ($table === 'settings' && in_array($key, IntegrationRegistry::secretKeys(), true) && is_string($row['value'] ?? null)) {
            $row['value'] = json_encode(Settings::encryptValue($key, json_decode($row['value'], true)));
        }

        return $row;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function encryptedUser(array $row): array
    {
        $encrypter = Fortify::currentEncrypter();

        foreach (['two_factor_secret', 'two_factor_recovery_codes'] as $column) {
            $value = $row[$column] ?? null;

            $row[$column] = is_string($value) ? $encrypter->encrypt($value) : null;
        }

        $row['remember_token'] = null;

        return $row;
    }

    private function sanitizedBlockContent(string $type, mixed $content): string
    {
        $decoded = is_string($content) ? json_decode($content, true) : $content;

        return (string) json_encode(BlockHtmlSanitizer::forBlock($type, is_array($decoded) ? $decoded : []), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private function normalizeFields(mixed $fields): string
    {
        $decoded = is_string($fields) ? json_decode($fields, true) : $fields;

        if (! is_array($decoded)) {
            return '[]';
        }

        $locale = config()->string('app.default_locale', 'en');

        $normalized = array_map(function (mixed $field) use ($locale): mixed {
            if (! is_array($field)) {
                return $field;
            }

            $label = $field['label'] ?? null;

            if (is_array($label)) {
                return $field;
            }

            $field['label'] = [$locale => is_scalar($label) ? (string) $label : ''];

            return $field;
        }, $decoded);

        return (string) json_encode($normalized, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @param  array<int, string>  $sources
     */
    private function restoreMedia(ZipArchive $zip, array $sources): void
    {
        $disk = Storage::disk(config()->string('filesystems.media'));
        $privateDisk = Storage::disk(config()->string('filesystems.private_media'));
        $privateSources = Media::query()->where('is_private', true)->pluck('source')->flip();

        foreach ($sources as $source) {
            $contents = (string) $zip->getFromName($source);

            if (in_array('image/svg+xml', $this->mimeTypesFor($source), true)) {
                $contents = (string) new Sanitizer()->sanitize($contents);
            }

            ($privateSources->has($source) ? $privateDisk : $disk)->put($source, $contents);
        }
    }

    private function grantRecordTypeAbilities(): void
    {
        $grant = new GrantRecordTypeAbilitiesAction;

        foreach (RecordType::query()->pluck('key') as $key) {
            $grant->handle((string) $key);
        }
    }

    private function flushCaches(): void
    {
        Settings::flush();

        cache()->forget('site-locales');
        cache()->forget(RedirectService::CACHE_KEY);
    }
}
