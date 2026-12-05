<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Migration;

use ExecKernel\Domain\Migration\MigrationPlan;
use InvalidArgumentException;
use Symfony\Component\Yaml\Yaml;

final class MigrationPlanParser
{
    /**
     * Parse a migration plan from a file path.
     *
     * @param string $path Path to the migration file.
     * @return MigrationPlan Parsed migration plan.
     *
     * @throws InvalidArgumentException When the file is missing or invalid.
     */
    public function parseFile(string $path): MigrationPlan
    {
        if (!is_file($path)) {
            throw new InvalidArgumentException(sprintf('Archivo de migración no encontrado: %s.', $path));
        }

        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new InvalidArgumentException(sprintf('No se pudo leer el archivo de migración: %s.', $path));
        }

        $format = $this->detectFormat($path, $contents);

        return $this->parseString($contents, $format);
    }

    /**
     * Parse a migration plan from raw contents.
     *
     * @param string $contents Raw migration contents.
     * @param string|null $format Optional format override (json|yaml).
     * @return MigrationPlan Parsed migration plan.
     *
     * @throws InvalidArgumentException When the contents are invalid or unsupported.
     */
    public function parseString(string $contents, ?string $format = null): MigrationPlan
    {
        $resolvedFormat = $format ?? $this->detectFormat(null, $contents);
        $data = $this->decodeContents($contents, $resolvedFormat);

        return $this->parsePayload($data);
    }

    private function detectFormat(?string $path, string $contents): string
    {
        if ($path !== null) {
            $lower = strtolower($path);
            if (str_ends_with($lower, '.json')) {
                return 'json';
            }
            if (str_ends_with($lower, '.yaml') || str_ends_with($lower, '.yml')) {
                return 'yaml';
            }
        }

        $trimmed = ltrim($contents);
        if ($trimmed !== '' && (str_starts_with($trimmed, '{') || str_starts_with($trimmed, '['))) {
            return 'json';
        }

        return 'yaml';
    }

    private function decodeContents(string $contents, string $format): mixed
    {
        if ($format === 'json') {
            try {
                $decoded=(new \ExecKernel\SessionStore\SessionStatePersistenceSerializer())->decode($contents);
                if(!isset($decoded['version']))return $decoded; // preserve required-version diagnostic
                $shape=json_decode($contents,false,512,JSON_THROW_ON_ERROR);
                if (property_exists($shape,'actions')&&!is_array($shape->actions)) throw new InvalidArgumentException('actions debe ser una lista JSON.');
                foreach($shape->actions??[] as $row)if(!$row instanceof \stdClass)throw new InvalidArgumentException('Cada acción debe ser un objeto.');
                return $decoded;
            } catch (\ExecKernel\Exception\SerializationException|\JsonException) {
                throw new InvalidArgumentException('JSON inválido o ambiguo en migración.');
            }
        }

        if ($format === 'yaml') {
            if (class_exists(Yaml::class)) {
                try {return Yaml::parse($contents, Yaml::PARSE_EXCEPTION_ON_INVALID_TYPE);}
                catch (\Symfony\Component\Yaml\Exception\ParseException) {throw new InvalidArgumentException('YAML inválido en migración.');}
            }

            if (function_exists('yaml_parse')) {
                $parsed = yaml_parse($contents);
                if ($parsed === false) {
                    throw new InvalidArgumentException('YAML inválido en migración.');
                }

                return $parsed;
            }

            throw new InvalidArgumentException('No hay parser YAML disponible para migraciones.');
        }

        throw new InvalidArgumentException(sprintf('Formato de migración no soportado: %s.', $format));
    }

    private function parsePayload(mixed $payload): MigrationPlan
    {
        if (!is_array($payload)) {
            throw new InvalidArgumentException('El contenido de migración debe ser un objeto o mapa válido.');
        }

        $version = $payload['version'] ?? null;
        if (!is_string($version) || trim($version) === '') {
            throw new InvalidArgumentException('La migración requiere un campo version válido.');
        }

        $author = $payload['author'] ?? null;
        if ($author !== null && !is_string($author)) {
            throw new InvalidArgumentException('El campo author debe ser un string.');
        }

        $description = $payload['description'] ?? null;
        if ($description !== null && !is_string($description)) {
            throw new InvalidArgumentException('El campo description debe ser un string.');
        }

        $actions = $payload['actions'] ?? null;
        if (!is_array($actions) || !array_is_list($actions)) {
            throw new InvalidArgumentException('El campo actions debe ser una lista de acciones.');
        }

        \ExecKernel\Domain\Migration\MigrationVersion::parts($version);
        if($actions===[])throw new InvalidArgumentException('El plan requiere acciones.');
        foreach ($actions as $action) {
            if (!is_array($action)) {
                throw new InvalidArgumentException('Cada acción debe ser un objeto válido.');
            }

            $type = $action['type'] ?? null;
            if (!is_string($type) || \ExecKernel\Domain\Migration\MigrationAction::tryFrom($type)===null) {
                throw new InvalidArgumentException('Cada acción requiere un campo type válido.');
            }
        }

        return new MigrationPlan(
            version: $version,
            author: $author,
            description: $description,
            actions: $actions,
            sourceSnapshotHash: $this->sourceHash($payload),
        );
    }
    private function sourceHash(array $payload):?string
    {
        $hash=$payload['source_snapshot_hash']??null;
        if($hash!==null&&!is_string($hash))throw new InvalidArgumentException('Hash de origen inválido.');
        return $hash;
    }

}
