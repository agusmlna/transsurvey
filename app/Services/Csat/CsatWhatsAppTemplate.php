<?php

namespace App\Services\Csat;

use App\Models\Invitation;
use App\Models\Survey;
use App\Models\Workspace;

/**
 * Menyusun components pesan template WhatsApp dari data undangan.
 *
 * Urutan parameter body diatur di CXP_WA_TEMPLATE_PARAMS karena setiap
 * template punya susunan sendiri. Parameter yang tidak dikenal tetap dikirim
 * sebagai string kosong supaya posisi parameter lain tidak bergeser.
 */
class CsatWhatsAppTemplate
{
    /**
     * @return array<int, array<string, mixed>>
     */
    public function components(Invitation $invitation, Workspace $workspace): array
    {
        $values = $this->values($invitation, $workspace);
        $components = [];

        $bodyParams = $this->bodyParams($invitation, $workspace);

        if ($bodyParams !== []) {
            $components[] = [
                'type' => 'body',
                'parameters' => $bodyParams,
            ];
        }

        $buttonParam = trim((string) config('cxp.whatsapp.button_url_param', ''));

        if ($buttonParam !== '') {
            $buttonValue = (string) ($values[$buttonParam] ?? '');

            if ($buttonValue !== '') {
                $components[] = [
                    'type' => 'button',
                    'sub_type' => 'url',
                    'index' => '0',
                    'parameters' => [['type' => 'text', 'text' => $buttonValue]],
                ];
            }
        }

        return $components;
    }

    public function templateId(Workspace|string|int|null $workspace = null, ?Survey $template = null): string
    {
        $selected = trim((string) ($template?->csat_wa_template_id ?? ''));
        if ($selected !== '') {
            return $selected;
        }

        $code = $workspace instanceof Workspace
            ? (string) $workspace->code
            : trim((string) $workspace);

        if ($code !== '') {
            $overrides = (array) config('cxp.whatsapp.template_ids', []);
            $override = trim((string) ($overrides[$code] ?? ''));

            if ($override !== '') {
                return $override;
            }
        }

        return trim((string) config('cxp.whatsapp.template_id', ''));
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function bodyParams(Invitation $invitation, Workspace $workspace): array
    {
        $values = $this->values($invitation, $workspace);
        $meta = is_array($invitation->survey?->csat_wa_template_meta) ? $invitation->survey->csat_wa_template_meta : null;
        $expected = $this->expectedBodyParams($meta);

        $configured = array_values(array_filter(
            array_map(fn ($key): string => trim((string) $key), (array) config('cxp.whatsapp.template_params', [])),
            fn (string $key): bool => $key !== '',
        ));

        if ($expected !== null) {
            if ($expected['count'] === 0) {
                return [];
            }

            if (($expected['format'] ?? '') === 'NAMED' && $expected['names'] !== []) {
                $params = [];
                foreach ($expected['names'] as $name) {
                    $key = $this->resolveValueKey($name, $configured, $values);
                    $params[] = ['type' => 'text', 'parameter_name' => $name, 'text' => (string) ($values[$key] ?? '')];
                }

                return $params;
            }

            $params = [];
            for ($i = 0; $i < $expected['count']; $i++) {
                $key = $configured[$i] ?? $this->defaultKeyForIndex($i, $expected['count']);
                $params[] = ['type' => 'text', 'text' => (string) ($values[$key] ?? '')];
            }

            return $params;
        }

        if ($configured === []) {
            return [];
        }

        return array_map(
            fn (string $key): array => ['type' => 'text', 'text' => (string) ($values[$key] ?? '')],
            $configured,
        );
    }

    /**
     * @param  array<string, mixed>|null  $meta
     * @return array{count: int, format: string, names: array<int, string>}|null
     */
    private function expectedBodyParams(?array $meta): ?array
    {
        if ($meta === null) {
            return null;
        }

        $format = strtoupper(trim((string) ($meta['parameter_format'] ?? '')));
        $components = is_array($meta['components'] ?? null) ? $meta['components'] : [];

        foreach ($components as $component) {
            if (! is_array($component)) {
                continue;
            }

            if (strtoupper(trim((string) ($component['type'] ?? ''))) !== 'BODY') {
                continue;
            }

            $text = (string) ($component['text'] ?? '');
            preg_match_all('/\{\{\s*([a-zA-Z0-9_]+)\s*\}\}/', $text, $matches);
            $names = array_values(array_unique(array_filter(array_map(
                fn ($v): string => trim((string) $v),
                $matches[1] ?? [],
            ), fn (string $v): bool => $v !== '')));

            if ($names !== []) {
                $isNamed = $format === 'NAMED' || ! array_reduce($names, fn ($carry, $n) => $carry && ctype_digit($n), true);
                return [
                    'count' => count($names),
                    'format' => $isNamed ? 'NAMED' : 'POSITIONAL',
                    'names' => $isNamed ? $names : [],
                ];
            }

            $example = $component['example'] ?? null;
            if (is_array($example)) {
                $bodyText = $example['body_text'] ?? $example['body_text_named_params'] ?? null;
                if (is_array($bodyText)) {
                    $first = $bodyText[0] ?? $bodyText;
                    if (is_array($first)) {
                        if (isset($first[0])) {
                            return ['count' => count($first), 'format' => 'POSITIONAL', 'names' => []];
                        }
                        $named = [];
                        foreach ($first as $param) {
                            if (is_array($param) && isset($param['param_name'])) {
                                $named[] = trim((string) $param['param_name']);
                            }
                        }
                        $named = array_values(array_filter($named, fn ($v) => $v !== ''));
                        if ($named !== []) {
                            return ['count' => count($named), 'format' => 'NAMED', 'names' => $named];
                        }
                    }
                }
            }

            return ['count' => 0, 'format' => $format ?: 'POSITIONAL', 'names' => []];
        }

        return null;
    }

    private function resolveValueKey(string $name, array $configured, array $values): string
    {
        $normalized = strtolower(trim($name));
        $aliases = [
            'name' => 'customer_name',
            'customername' => 'customer_name',
            'nama' => 'customer_name',
            'link' => 'survey_url',
            'url' => 'survey_url',
            'surveyurl' => 'survey_url',
            'ticket' => 'ticket_id',
            'ticketid' => 'ticket_id',
        ];

        if (isset($values[$normalized])) {
            return $normalized;
        }

        $alias = $aliases[str_replace(['_', '-', ' '], '', $normalized)] ?? null;
        if ($alias !== null && isset($values[$alias])) {
            return $alias;
        }

        foreach ($configured as $key) {
            if (strtolower($key) === $normalized) {
                return $key;
            }
        }

        return $normalized;
    }

    private function defaultKeyForIndex(int $index, int $count): string
    {
        if ($count === 1) {
            return 'survey_url';
        }

        return match ($index) {
            0 => 'customer_name',
            1 => 'survey_url',
            2 => 'ticket_id',
            3 => 'project_name',
            default => '',
        };
    }

    /**
     * Override sementara untuk uji pengiriman WA. Saat kosong, URL tetap
     * berasal dari APP_URL lewat surveyUrl() seperti alur normal.
     */
    private function surveyUrl(Invitation $invitation): string
    {
        $override = trim((string) config('cxp.whatsapp.test_survey_url', ''));

        return $override !== '' ? $override : $invitation->surveyUrl();
    }

    /**
     * @return array<string, string>
     */
    private function values(Invitation $invitation, Workspace $workspace): array
    {
        return [
            'customer_name' => (string) ($invitation->recipient_name ?: $invitation->client?->name ?: ''),
            'survey_url' => $this->surveyUrl($invitation),
            'project_name' => (string) $workspace->name,
            'project_code' => (string) $workspace->code,
            'ticket_id' => (string) $invitation->ticket_id,
        ];
    }
}
