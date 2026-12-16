<?php

declare(strict_types=1);

namespace App\Scanner\Code;

use JsonException;

/** Parsed Trivy JSON (schema v2). Items are raw Trivy arrays tagged with their Result Target. */
final class TrivyReport
{
    /**
     * @param  list<array{target: string, item: array<string, mixed>}>  $vulnerabilities
     * @param  list<array{target: string, item: array<string, mixed>}>  $secrets
     * @param  list<array{target: string, item: array<string, mixed>}>  $misconfigurations
     */
    private function __construct(
        private readonly array $vulnerabilities,
        private readonly array $secrets,
        private readonly array $misconfigurations,
    ) {}

    /** @throws TrivyException */
    public static function fromJson(string $json): self
    {
        try {
            $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new TrivyException('Trivy produced invalid JSON: '.$e->getMessage(), 0, $e);
        }

        if (! is_array($data)) {
            throw new TrivyException('Trivy produced unexpected JSON (not an object).');
        }

        $vulns = $secrets = $misconfigs = [];

        // Trivy omits Results, or emits null, when there is nothing to report.
        $results = $data['Results'] ?? [];
        foreach (is_array($results) ? $results : [] as $result) {
            if (! is_array($result)) {
                continue;
            }
            $target = (string) ($result['Target'] ?? '');

            foreach (self::items($result['Vulnerabilities'] ?? null) as $item) {
                $vulns[] = ['target' => $target, 'item' => $item];
            }
            foreach (self::items($result['Secrets'] ?? null) as $item) {
                $secrets[] = ['target' => $target, 'item' => $item];
            }
            foreach (self::items($result['Misconfigurations'] ?? null) as $item) {
                if (($item['Status'] ?? null) === 'FAIL') {
                    $misconfigs[] = ['target' => $target, 'item' => $item];
                }
            }
        }

        return new self($vulns, $secrets, $misconfigs);
    }

    /** @return list<array{target: string, item: array<string, mixed>}> */
    public function vulnerabilities(): array
    {
        return $this->vulnerabilities;
    }

    /** @return list<array{target: string, item: array<string, mixed>}> */
    public function secrets(): array
    {
        return $this->secrets;
    }

    /** Failed checks only. @return list<array{target: string, item: array<string, mixed>}> */
    public function misconfigurations(): array
    {
        return $this->misconfigurations;
    }

    /** @return list<array<string, mixed>> */
    private static function items(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, 'is_array')) : [];
    }
}
