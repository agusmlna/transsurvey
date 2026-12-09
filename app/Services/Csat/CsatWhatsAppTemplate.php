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

    /**
     * Wording template WhatsApp sebagai teks biasa untuk pesan tautan manual.
     *
     * Menggabungkan HEADER/BODY/FOOTER/BUTTONS/CAROUSEL dan mengisi placeholder
     * dengan nilai yang sama seperti components() saat template dikirim.
     * String kosong berarti template tidak punya wording yang bisa dirender,
     * sehingga pemanggil boleh memakai wording email.
     */
    public function plainText(Invitation $invitation, Workspace $workspace): string
    {
        $meta = is_array($invitation->survey?->csat_wa_template_meta)
            ? $invitation->survey->csat_wa_template_meta
            : null;

        $components = is_array($meta['components'] ?? null)
            ? array_values(array_filter($meta['components'], fn ($component): bool => is_array($component)))
            : [];

        if ($components === []) {
            return '';
        }

        // Pesan tautan manual harus memuat tautan undangan yang benar-benar
        // dikirim ke customer. Override CXP_WA_TEST_SURVEY_URL hanya untuk uji
        // kirim WhatsApp, bukan untuk pesan tautan.
        $values = $this->values($invitation, $workspace, false);
        $params = $this->bodyParams($invitation, $workspace, false);
        $configured = $this->configuredKeys();
        $parts = [];

        $renderText = fn (string $text): string => trim(
            $this->renderPlaceholders($text, $values, $params, $configured),
        );

        foreach ($components as $component) {
            $type = strtoupper(trim((string) ($component['type'] ?? '')));

            if (in_array($type, ['HEADER', 'BODY', 'FOOTER'], true)) {
                $text = $renderText((string) ($component['text'] ?? ''));

                if ($text !== '') {
                    $parts[] = $text;
                }

                continue;
            }

            if ($type === 'BUTTONS') {
                $labels = $this->buttonLabels($component);

                if ($labels !== []) {
                    $parts[] = implode("\n", $labels);
                }

                continue;
            }

            if ($type !== 'CAROUSEL') {
                continue;
            }

            foreach ((array) ($component['cards'] ?? []) as $card) {
                if (! is_array($card)) {
                    continue;
                }

                $cardParts = [];

                foreach ((array) ($card['components'] ?? []) as $cardComponent) {
                    if (! is_array($cardComponent)) {
                        continue;
                    }

                    $cardType = strtoupper(trim((string) ($cardComponent['type'] ?? '')));

                    if (in_array($cardType, ['HEADER', 'BODY', 'FOOTER'], true)) {
                        $text = $renderText((string) ($cardComponent['text'] ?? ''));

                        if ($text !== '') {
                            $cardParts[] = $text;
                        }
                    } elseif ($cardType === 'BUTTONS') {
                        $labels = $this->buttonLabels($cardComponent);

                        if ($labels !== []) {
                            $cardParts[] = implode("\n", $labels);
                        }
                    }
                }

                if ($cardParts !== []) {
                    $parts[] = implode("\n", $cardParts);
                }
            }
        }

        return trim(implode("\n\n", array_filter($parts, fn (string $part): bool => $part !== '')));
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
    private function bodyParams(Invitation $invitation, Workspace $workspace, bool $useTestUrl = true): array
    {
        $values = $this->values($invitation, $workspace, $useTestUrl);
        $meta = is_array($invitation->survey?->csat_wa_template_meta) ? $invitation->survey->csat_wa_template_meta : null;
        $expected = $this->expectedBodyParams($meta);

        $configured = $this->configuredKeys();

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

    /**
     * @param  array<string, mixed>  $component
     * @return array<int, string>
     */
    private function buttonLabels(array $component): array
    {
        $labels = [];

        foreach ((array) ($component['buttons'] ?? []) as $button) {
            if (! is_array($button)) {
                continue;
            }

            $label = trim((string) ($button['text'] ?? ''));

            if ($label !== '') {
                $labels[] = $label;
            }
        }

        return $labels;
    }

    /**
     * @param  array<string, string>  $values
     * @param  array<int, array<string, string>>  $params
     * @param  array<int, string>  $configured
     */
    private function renderPlaceholders(string $text, array $values, array $params, array $configured): string
    {
        if ($text === '') {
            return '';
        }

        return (string) preg_replace_callback(
            '/\{\{\s*([a-zA-Z0-9_]+)\s*\}\}/',
            function (array $match) use ($values, $params, $configured): string {
                $token = (string) ($match[1] ?? '');
                $normalized = strtolower(trim($token));

                foreach ($params as $param) {
                    if (! is_array($param)) {
                        continue;
                    }

                    $name = strtolower(trim((string) ($param['parameter_name'] ?? '')));

                    if ($name !== '' && $name === $normalized) {
                        return (string) ($param['text'] ?? '');
                    }
                }

                $key = $this->resolveValueKey($token, $configured, $values);

                if (isset($values[$key])) {
                    return (string) $values[$key];
                }

                if (ctype_digit($token)) {
                    $index = (int) $token - 1;

                    if (isset($params[$index]['text'])) {
                        return (string) $params[$index]['text'];
                    }
                }

                // Placeholder tidak dikenal dibiarkan apa adanya supaya tidak
                // menghilangkan informasi dari template.
                return (string) ($match[0] ?? '');
            },
            $text,
        );
    }

    /**
     * @return array<int, string>
     */
    private function configuredKeys(): array
    {
        return array_values(array_filter(
            array_map(fn ($key): string => trim((string) $key), (array) config('cxp.whatsapp.template_params', [])),
            fn (string $key): bool => $key !== '',
        ));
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
    private function values(Invitation $invitation, Workspace $workspace, bool $useTestUrl = true): array
    {
        return [
            'customer_name' => (string) ($invitation->recipient_name ?: $invitation->client?->name ?: ''),
            'survey_url' => $useTestUrl ? $this->surveyUrl($invitation) : $invitation->surveyUrl(),
            'project_name' => (string) $workspace->name,
            'project_code' => (string) $workspace->code,
            'ticket_id' => (string) $invitation->ticket_id,
        ];
    }
}
