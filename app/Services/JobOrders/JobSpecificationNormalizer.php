<?php

namespace App\Services\JobOrders;

use Illuminate\Support\Arr;
use Illuminate\Support\Str;

class JobSpecificationNormalizer
{
    public const int SPEC_VERSION = 1;

    /** @var list<string> */
    public const array PROCESS_INKS = ['C', 'M', 'Y', 'K'];

    /** @var list<string> */
    public const array ARTWORK_SOURCES = ['print_ready', 'new_design'];

    /** @var list<string> */
    public const array DIELINE_SOURCES = ['existing', 'new'];

    /** @var list<string> */
    public const array PRINT_SIDES = ['one', 'both', 'unprinted'];

    /** @var list<string> */
    public const array INK_MODES = ['black', 'cmyk', 'spot', 'custom'];

    /** @var list<string> */
    public const array PRINTING_METHODS = ['none', 'simplex', 'sheetwise', 'work_and_turn'];

    /** @var list<string> */
    public const array LEGACY_FLAT_KEYS = [
        'new_design',
        'redesign',
        'new_dielines',
        'old_dielines',
        'one_side_print',
        'back_side_print',
        'work_and_turn',
        'full_color',
        'colors_used',
        'amount_of_colors',
        'panton_no1',
        'panton_no2',
        'panton_no3',
    ];

    /** @var list<string> */
    public const array BOOK_ONLY_KEYS = [
        'page_no',
        'binding_type',
        'edition',
        'books_per_package',
        'text_color_no',
        'cover_color_no',
        'cover_ups',
        'typing',
        'layout_design',
        'cover_design',
        'selling_price',
        'spine_has_text',
        'cover_inner_printing',
        'dont_insert_printer_name',
        'cover_proof',
        'lamination',
    ];

    /** @var list<string> */
    public const array PRINT_JOB_TYPES = ['packages', 'labels', 'stickers', 'vouchers'];

    /** @var list<string> */
    public const array DIELINE_JOB_TYPES = ['packages', 'labels', 'stickers'];

    /** @var array<string, string> */
    private const array PRINT_LABELS = [
        'typing' => 'Typing',
        'layout_design' => 'Layout Design',
        'cover_design' => 'Cover Design',
        'selling_price' => 'Selling Price on Cover',
        'spine_has_text' => 'Spine has text',
        'cover_inner_printing' => 'Cover inner printing',
        'dont_insert_printer_name' => "Don't insert printer name",
        'cover_proof' => 'Cover Proof',
        'lamination' => 'Lamination',
        'page_no' => 'Number of Pages',
        'edition' => 'Edition',
        'text_color_no' => 'Number of Colors (Text)',
        'cover_color_no' => 'Number of Colors (Cover)',
        'cover_ups' => 'Cover Ups',
        'books_per_package' => 'Books per Package',
        'binding_type' => 'Binding Type',
        'new_design' => 'New Design',
        'redesign' => 'Redesign',
        'new_dielines' => 'New dielines',
        'old_dielines' => 'Old dielines',
        'full_color' => 'Full color',
        'one_side_print' => 'One side print',
        'back_side_print' => 'Back side print',
        'work_and_turn' => 'Work and Turn',
        'amount_of_colors' => 'Amount of Colors',
        'printing_ups' => 'Printing Ups',
        'diecutting_ups' => 'Diecutting Ups',
        'numbering_ups' => 'Numbering Ups',
        'pieces_per_sheet' => 'Pieces per sheet',
        'colors_used' => 'Colors Used',
        'panton_no1' => 'Panton No 1',
        'panton_no2' => 'Panton No 2',
        'panton_no3' => 'Panton No 3',
    ];

    /**
     * @param  array<string, mixed>|null  $rawServices
     * @return array{
     *     spec_version: int,
     *     is_legacy: bool,
     *     needs_review: bool,
     *     review_flags: list<string>,
     *     normalized: array<string, mixed>,
     *     summary: array<string, mixed>
     * }
     */
    public function normalize(string $jobType, ?array $rawServices): array
    {
        $raw = $rawServices ?? [];
        $hasStructured = $this->hasStructuredSpec($raw);
        $hasLegacy = $this->hasLegacyKeys($raw);
        $reviewFlags = [];

        if ($jobType === 'books') {
            $normalized = [...Arr::only($raw, ['spec_version', 'costing_version', 'components', 'finishing', 'consumables', 'commercial']), ...$this->normalizeBookServices($raw)];

            return [
                'spec_version' => self::SPEC_VERSION,
                'is_legacy' => ! $hasStructured && $hasLegacy,
                'needs_review' => false,
                'review_flags' => [],
                'normalized' => $normalized,
                'summary' => [
                    'page_count' => $normalized['product']['page_count'] ?? null,
                    'binding' => $normalized['product']['binding'] ?? null,
                ],
            ];
        }

        if ($hasStructured) {
            $normalized = $this->normalizeStructuredPrintServices($jobType, $raw, $reviewFlags);
        } else {
            $normalized = $this->mapLegacyPrintServices($jobType, $raw, $reviewFlags);
        }

        $primary = $this->extractPrimaryComponent($normalized);
        $inkSummary = $this->describeComponentInks($primary);
        $yieldSummary = $this->describeYields($jobType, $normalized);

        if (($primary['printing_method'] ?? null) === 'work_and_turn' && ($primary['print_sides'] ?? null) === 'both') {
            $reviewFlags[] = 'Work-and-turn printing requires a verified imposition and manual costing review.';
        }

        $reviewFlags = array_values(array_unique($reviewFlags));

        return [
            'spec_version' => self::SPEC_VERSION,
            'is_legacy' => ! $hasStructured && $hasLegacy,
            'needs_review' => $reviewFlags !== [],
            'review_flags' => $reviewFlags,
            'normalized' => $normalized,
            'summary' => [
                ...$inkSummary,
                'yields' => $yieldSummary,
                'artwork_source' => $normalized['product']['artwork_source'] ?? null,
                'dieline_source' => $normalized['product']['dieline_source'] ?? null,
            ],
        ];
    }

    /**
     * Return form-friendly state without mutating the underlying record.
     *
     * @param  array<string, mixed>|null  $rawServices
     * @return array<string, mixed>
     */
    public function forForm(string $jobType, ?array $rawServices): array
    {
        $normalized = $this->normalize($jobType, $rawServices)['normalized'];

        if ($jobType !== 'books' && isset($normalized['components'][0]) && is_array($normalized['components'][0])) {
            $component = $normalized['components'][0];
            if (array_key_exists('back_same_as_front', $component)) {
                $normalized['components'][0]['back_same_as_front'] = $this->isBackSameAsFront($component['back_same_as_front'])
                    ? 'same'
                    : 'different';
            }
            if (isset($component['front']) && is_array($component['front'])) {
                $normalized['components'][0]['front'] = $this->faceForForm($component['front']);
            }
            if (isset($component['back']) && is_array($component['back'])) {
                $normalized['components'][0]['back'] = $this->faceForForm($component['back']);
            }
        }

        if (in_array($normalized['product']['artwork_source'] ?? null, ['redesign'], true)) {
            $normalized['product']['artwork_source'] = 'new_design';
        }

        return $normalized;
    }

    /**
     * Return review warnings for legacy or ambiguous specifications.
     *
     * @param  array<string, mixed>|null  $rawServices
     * @return list<string>
     */
    public function reviewFlagsFor(string $jobType, ?array $rawServices): array
    {
        return $this->normalize($jobType, $rawServices)['review_flags'];
    }

    /**
     * Strip inactive mode keys and legacy contradictory keys before persisting.
     *
     * @param  array<string, mixed>|null  $rawServices
     * @param  array<string, mixed>|null  $existingServices
     * @return array<string, mixed>
     */
    public function sanitizeForSave(string $jobType, ?array $rawServices, ?array $existingServices = null): array
    {
        $raw = $rawServices ?? [];
        $existing = $existingServices ?? [];

        if ($jobType === 'books') {
            $book = $this->normalizeBookServices($raw);
            $preserved = Arr::only($raw, ['costing_version', 'components', 'finishing', 'consumables', 'commercial']);
            if ($preserved === [] && $existing !== []) {
                $preserved = Arr::only($existing, ['costing_version', 'components', 'finishing', 'consumables', 'commercial']);
            }

            return array_filter([
                'spec_version' => self::SPEC_VERSION,
                ...$preserved,
                ...$book,
            ], fn (mixed $value): bool => $value !== null);
        }

        $result = $this->normalize($jobType, $raw);
        $clean = $result['normalized'];

        // Remove legacy flat keys once saved through the structured schema.
        foreach ([...self::LEGACY_FLAT_KEYS, ...self::BOOK_ONLY_KEYS] as $legacyKey) {
            unset($clean[$legacyKey]);
        }

        // Preserve non-Specification keys managed by Phase 2 estimator when not supplied by the form.
        foreach (['costing_version', 'finishing', 'consumables', 'commercial'] as $preservedKey) {
            if (! array_key_exists($preservedKey, $clean) && array_key_exists($preservedKey, $existing)) {
                $clean[$preservedKey] = $existing[$preservedKey];
            }
        }

        // Clean product subkeys for inactive modes.
        $product = is_array($clean['product'] ?? null) ? $clean['product'] : [];
        $artworkSource = $product['artwork_source'] ?? 'print_ready';
        if ($artworkSource === 'redesign') {
            $artworkSource = 'new_design';
        }
        if (! in_array($artworkSource, self::ARTWORK_SOURCES, true)) {
            $artworkSource = 'print_ready';
        }
        $product['artwork_source'] = $artworkSource;

        unset($product['previous_job_order_id'], $product['previous_revision_note'], $product['artwork_changes']);
        if ($artworkSource !== 'new_design') {
            unset($product['design_brief']);
        }

        if (! in_array($jobType, self::DIELINE_JOB_TYPES, true)) {
            unset($product['dieline_source'], $product['dieline_id'], $product['measured_blank_width_mm'], $product['measured_blank_height_mm'], $product['blank_dimensions_confirmed']);
        } else {
            $dielineSource = $product['dieline_source'] ?? null;
            if (! in_array($dielineSource, self::DIELINE_SOURCES, true)) {
                unset($product['dieline_source'], $product['dieline_id']);
            } elseif ($dielineSource === 'existing') {
                unset($product['measured_blank_width_mm'], $product['measured_blank_height_mm'], $product['blank_dimensions_confirmed']);
            } else {
                unset($product['dieline_id']);
            }
        }

        $clean['product'] = array_filter($product, fn (mixed $value): bool => $value !== null && $value !== '');

        // Clean primary component for inactive print modes while preserving non-stock components.
        $components = is_array($clean['components'] ?? null) ? $clean['components'] : [];
        $primary = $this->sanitizePrimaryComponent($this->extractPrimaryComponent($clean));
        $extraComponents = $this->extractSecondaryComponents($components);
        $clean['components'] = array_values([$primary, ...$extraComponents]);

        // Job-type specific yield keys.
        if ($jobType === 'vouchers') {
            unset($clean['diecutting_ups']);
        } else {
            unset($clean['numbering_ups']);
        }

        foreach (['printing_ups', 'diecutting_ups', 'numbering_ups', 'pieces_per_sheet'] as $yieldKey) {
            if (array_key_exists($yieldKey, $clean) && blank($clean[$yieldKey])) {
                unset($clean[$yieldKey]);
            }
        }

        $clean['spec_version'] = self::SPEC_VERSION;

        return $clean;
    }

    /**
     * Validate active mode inputs. Inactive mode data is ignored.
     *
     * @param  array<string, mixed>|null  $rawServices
     * @return array<string, string>
     */
    public function validate(string $jobType, ?array $rawServices): array
    {
        if ($jobType === 'books') {
            return [];
        }

        $raw = $rawServices ?? [];
        if (! $this->hasStructuredSpec($raw)) {
            return [];
        }

        $errors = [];
        $primary = $this->extractPrimaryComponent($raw);
        $printSides = (string) ($primary['print_sides'] ?? 'one');

        if (! in_array($printSides, self::PRINT_SIDES, true)) {
            $errors['services.components.0.print_sides'] = 'Select one side, both sides, or unprinted.';

            return $errors;
        }

        if ($printSides === 'unprinted') {
            return $errors;
        }

        $front = is_array($primary['front'] ?? null) ? $primary['front'] : ['mode' => 'cmyk'];
        $frontErrors = $this->validateFace($front, 'services.components.0.front', 'Front');
        $errors = [...$errors, ...$frontErrors];

        if ($printSides === 'both') {
            $backSame = $this->isBackSameAsFront($primary['back_same_as_front'] ?? true);
            if (! $backSame) {
                $back = is_array($primary['back'] ?? null) ? $primary['back'] : ['mode' => 'cmyk'];
                $backErrors = $this->validateFace($back, 'services.components.0.back', 'Back');
                $errors = [...$errors, ...$backErrors];
            }
        }

        return $errors;
    }

    /**
     * Normalize spot color codes by trimming and collapsing whitespace and deduplicating
     * case-insensitively while preserving coated (C) and uncoated (U) suffixes distinctly.
     *
     * @param  array<int, mixed>|string|null  $spots
     * @return list<string>
     */
    public function normalizeSpotCodes(array|string|null $spots): array
    {
        if ($spots === null) {
            return [];
        }

        $rawList = is_array($spots) ? $spots : explode(',', $spots);
        $normalized = [];
        $seen = [];

        foreach ($rawList as $value) {
            if (! is_scalar($value)) {
                continue;
            }

            $code = trim((string) preg_replace('/\s+/', ' ', (string) $value));
            if ($code === '') {
                continue;
            }

            $code = (string) preg_replace_callback('/\b([cu])$/i', fn (array $m): string => strtoupper($m[1]), $code);
            $identity = mb_strtoupper($code);

            if (isset($seen[$identity])) {
                continue;
            }

            $seen[$identity] = true;
            $normalized[] = $code;
        }

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $component
     * @return array{
     *     print_sides: string,
     *     back_same_as_front: bool,
     *     front: array{mode: string, process: list<string>, spots: list<string>, inks: list<string>, count: int},
     *     back: array{mode: string, process: list<string>, spots: list<string>, inks: list<string>, count: int},
     *     front_colors: int,
     *     back_colors: int,
     *     printing_method: string,
     *     notation: string,
     *     summary: string
     * }
     */
    public function describeComponentInks(array $component): array
    {
        $printSides = (string) ($component['print_sides'] ?? 'one');
        if (! in_array($printSides, self::PRINT_SIDES, true)) {
            $printSides = 'one';
        }

        if ($printSides === 'unprinted') {
            $empty = ['mode' => 'none', 'process' => [], 'spots' => [], 'inks' => [], 'count' => 0];

            return [
                'print_sides' => 'unprinted',
                'back_same_as_front' => false,
                'front' => $empty,
                'back' => $empty,
                'front_colors' => 0,
                'back_colors' => 0,
                'printing_method' => 'none',
                'notation' => 'Unprinted',
                'summary' => 'Unprinted (0/0)',
            ];
        }

        $front = $this->resolveFace(is_array($component['front'] ?? null) ? $component['front'] : ['mode' => 'cmyk']);
        $backSame = $printSides === 'both' && $this->isBackSameAsFront($component['back_same_as_front'] ?? true);

        if ($printSides === 'one') {
            $back = ['mode' => 'none', 'process' => [], 'spots' => [], 'inks' => [], 'count' => 0];
            $method = 'simplex';
        } elseif ($backSame) {
            $back = $front;
            $method = ($component['printing_method'] ?? 'sheetwise') === 'work_and_turn' ? 'work_and_turn' : 'sheetwise';
        } else {
            $back = $this->resolveFace(is_array($component['back'] ?? null) ? $component['back'] : ['mode' => 'cmyk']);
            $method = ($component['printing_method'] ?? 'sheetwise') === 'work_and_turn' ? 'work_and_turn' : 'sheetwise';
        }

        $notation = "{$front['count']}/{$back['count']}";
        $frontText = $front['inks'] !== [] ? implode(', ', $front['inks']) : 'None';
        $parts = ["Front: {$frontText}"];
        if ($printSides === 'both') {
            $backText = $backSame ? 'Same as front ('.implode(', ', $back['inks']).')' : ($back['inks'] !== [] ? implode(', ', $back['inks']) : 'None');
            $parts[] = "Back: {$backText}";
        }

        return [
            'print_sides' => $printSides,
            'back_same_as_front' => $backSame,
            'front' => $front,
            'back' => $back,
            'front_colors' => $front['count'],
            'back_colors' => $back['count'],
            'printing_method' => $method,
            'notation' => $notation,
            'summary' => "{$notation} (".implode(' | ', $parts).')',
        ];
    }

    /**
     * Format allowed, non-pricing specifications for production PDF printouts.
     * Never exposes nested raw arrays, costing rates, overrides, or commercial data.
     *
     * @param  array<string, mixed>|null  $rawServices
     * @return list<string>
     */
    public function formatForPrint(string $jobType, ?array $rawServices): array
    {
        $raw = $rawServices ?? [];
        if ($raw === []) {
            return [];
        }

        if ($jobType === 'books' || ! $this->hasStructuredSpec($raw)) {
            return $this->formatLegacyOrBookForPrint($jobType, $raw);
        }

        $result = $this->normalize($jobType, $raw);
        $normalized = $result['normalized'];
        $product = is_array($normalized['product'] ?? null) ? $normalized['product'] : [];
        $summary = $result['summary'];
        $lines = [];

        if (filled($product['artwork_source'] ?? null)) {
            $lines[] = 'Artwork: '.match ($product['artwork_source']) {
                'print_ready' => 'Print-ready',
                'new_design' => 'New design',
                'redesign' => 'Redesign',
                default => Str::headline((string) $product['artwork_source']),
            };
        }

        if (($product['artwork_source'] ?? null) === 'redesign' && filled($product['artwork_changes'] ?? null)) {
            $lines[] = 'Artwork changes: '.trim((string) $product['artwork_changes']);
        }

        if (in_array($jobType, self::DIELINE_JOB_TYPES, true) && filled($product['dieline_source'] ?? null)) {
            $lines[] = 'Dieline: '.match ($product['dieline_source']) {
                'existing' => 'Existing die/dieline',
                'new' => 'New dieline',
                default => Str::headline((string) $product['dieline_source']),
            };
        }

        if (filled($product['measured_blank_width_mm'] ?? null) && filled($product['measured_blank_height_mm'] ?? null)) {
            $lines[] = 'Measured blank: '.$product['measured_blank_width_mm'].' x '.$product['measured_blank_height_mm'].' mm';
        }

        if (! empty($product['revised_artwork'])) {
            $lines[] = 'Revised artwork · check proof, inks and plates';
        }
        foreach (['finish' => 'Finish', 'artwork_revision' => 'Artwork revision'] as $key => $label) {
            if (filled($product[$key] ?? null)) {
                $lines[] = $label.' · '.$product[$key];
            }
        }
        $sides = $summary['print_sides'] ?? 'one';
        $lines[] = 'Print sides: '.match ($sides) {
            'one' => 'One side',
            'both' => 'Both sides',
            'unprinted' => 'Unprinted',
            default => Str::headline((string) $sides),
        };
        $lines[] = 'Colors: '.$summary['summary'];

        if ($sides === 'both' && filled($summary['printing_method'] ?? null)) {
            $lines[] = 'Printing method: '.match ($summary['printing_method']) {
                'sheetwise' => 'Sheetwise',
                'work_and_turn' => 'Work and turn (verify imposition)',
                default => Str::headline((string) $summary['printing_method']),
            };
        }

        foreach ($summary['yields'] ?? [] as $label => $value) {
            $lines[] = "{$label}: {$value}";
        }

        if (filled($normalized['pieces_per_sheet'] ?? null)) {
            $lines[] = 'Pieces per sheet: '.$normalized['pieces_per_sheet'];
        }

        foreach ($result['review_flags'] as $flag) {
            $lines[] = 'Review: '.$flag;
        }

        return $lines;
    }

    /**
     * @param  array<string, mixed>  $services
     */
    public function hasStructuredSpec(array $services): bool
    {
        return (int) ($services['spec_version'] ?? 0) >= 1
            || isset($services['components'])
            || isset($services['product']);
    }

    /**
     * @param  array<string, mixed>  $services
     */
    public function hasLegacyKeys(array $services): bool
    {
        return array_intersect(self::LEGACY_FLAT_KEYS, array_keys($services)) !== [];
    }

    /**
     * @param  array<string, mixed>  $services
     * @return array<string, mixed>
     */
    private function normalizeBookServices(array $services): array
    {
        $clean = Arr::only($services, [...self::BOOK_ONLY_KEYS, 'product']);
        $product = is_array($clean['product'] ?? null) ? $clean['product'] : [];

        $pageCount = $clean['page_no'] ?? $product['page_count'] ?? null;
        $binding = $clean['binding_type'] ?? $product['binding'] ?? null;

        if ($pageCount !== null && $pageCount !== '') {
            $clean['page_no'] = (int) $pageCount;
            $product['page_count'] = (int) $pageCount;
        }

        if (filled($binding)) {
            $clean['binding_type'] = (string) $binding;
            $product['binding'] = (string) $binding;
        }

        if ($product !== []) {
            $clean['product'] = $product;
        } else {
            unset($clean['product']);
        }

        return $clean;
    }

    /**
     * @param  array<string, mixed>  $raw
     * @param  list<string>  $reviewFlags
     * @return array<string, mixed>
     */
    private function normalizeStructuredPrintServices(string $jobType, array $raw, array &$reviewFlags): array
    {
        $normalized = $raw;
        $normalized['spec_version'] = self::SPEC_VERSION;

        $product = is_array($raw['product'] ?? null) ? $raw['product'] : [];
        if (($product['artwork_source'] ?? null) === 'redesign') {
            $reviewFlags[] = 'Legacy Redesign artwork source was mapped to New design; review if needed.';
            $product['artwork_source'] = 'new_design';
        }
        if (blank($product['artwork_source'] ?? null)) {
            $product['artwork_source'] = 'print_ready';
        }
        if (in_array($jobType, self::DIELINE_JOB_TYPES, true) && blank($product['dieline_source'] ?? null) && filled($product['dieline_id'] ?? null)) {
            $product['dieline_source'] = 'existing';
        }
        $normalized['product'] = $product;

        $primary = $this->sanitizePrimaryComponent($this->extractPrimaryComponent($raw), preserveInactive: false);
        $extra = $this->extractSecondaryComponents(is_array($raw['components'] ?? null) ? $raw['components'] : []);
        $normalized['components'] = array_values([$primary, ...$extra]);

        if ($this->hasLegacyKeys($raw)) {
            $reviewFlags[] = 'Contains legacy specification keys alongside structured inputs; review before saving.';
        }

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $raw
     * @param  list<string>  $reviewFlags
     * @return array<string, mixed>
     */
    private function mapLegacyPrintServices(string $jobType, array $raw, array &$reviewFlags): array
    {
        $product = [];

        $newDesign = (bool) ($raw['new_design'] ?? false);
        $redesign = (bool) ($raw['redesign'] ?? false);
        if ($newDesign && $redesign) {
            $reviewFlags[] = 'Legacy record selected both New design and Redesign; confirm artwork source.';
            $product['artwork_source'] = 'new_design';
        } elseif ($newDesign) {
            $product['artwork_source'] = 'new_design';
        } elseif ($redesign) {
            $reviewFlags[] = 'Legacy Redesign artwork source was mapped to New design; review if needed.';
            $product['artwork_source'] = 'new_design';
        } else {
            $product['artwork_source'] = 'print_ready';
        }

        if (in_array($jobType, self::DIELINE_JOB_TYPES, true)) {
            $newDie = (bool) ($raw['new_dielines'] ?? false);
            $oldDie = (bool) ($raw['old_dielines'] ?? false);
            if ($newDie && $oldDie) {
                $reviewFlags[] = 'Legacy record selected both New dielines and Old dielines; confirm dieline source.';
            } elseif ($newDie) {
                $product['dieline_source'] = 'new';
            } elseif ($oldDie) {
                $product['dieline_source'] = 'existing';
            }
        }

        $oneSide = (bool) ($raw['one_side_print'] ?? false);
        $backSide = (bool) ($raw['back_side_print'] ?? false);
        $workAndTurn = (bool) ($raw['work_and_turn'] ?? false);

        if ($oneSide && $backSide) {
            $reviewFlags[] = 'Legacy record selected both One side print and Back side print; confirm print sides.';
            $printSides = 'both';
        } elseif ($backSide || $workAndTurn) {
            $printSides = 'both';
            $reviewFlags[] = 'Legacy back-side ink breakdown was not recorded separately; verify back inks.';
        } else {
            $printSides = 'one';
        }

        $spots = $this->normalizeSpotCodes([
            $raw['panton_no1'] ?? null,
            $raw['panton_no2'] ?? null,
            $raw['panton_no3'] ?? null,
        ]);

        $process = array_values(array_intersect(
            self::PROCESS_INKS,
            array_map(fn ($v): string => strtoupper(trim((string) $v)), is_array($raw['colors_used'] ?? null) ? $raw['colors_used'] : []),
        ));

        $fullColor = (bool) ($raw['full_color'] ?? false);
        if ($fullColor && $spots !== []) {
            $front = ['mode' => 'custom', 'process' => self::PROCESS_INKS, 'spots' => $spots];
        } elseif ($fullColor || ($process === self::PROCESS_INKS && $spots === [])) {
            $front = ['mode' => 'cmyk'];
        } elseif ($process === ['K'] && $spots === []) {
            $front = ['mode' => 'black'];
        } elseif ($process === [] && $spots !== []) {
            $front = ['mode' => 'spot', 'spots' => $spots];
        } elseif ($process !== [] || $spots !== []) {
            $front = ['mode' => 'custom', 'process' => $process, 'spots' => $spots];
        } else {
            $front = ['mode' => 'cmyk'];
            if (filled($raw['amount_of_colors'] ?? null) && (int) $raw['amount_of_colors'] > 0 && (int) $raw['amount_of_colors'] !== 4) {
                $reviewFlags[] = 'Legacy record specified '.$raw['amount_of_colors'].' colors without exact ink breakdown; confirm inks.';
            }
        }

        $component = [
            'role' => 'stock',
            'print_sides' => $printSides,
            'front' => $front,
            'printing_method' => $printSides === 'both'
                ? ($workAndTurn ? 'work_and_turn' : 'sheetwise')
                : 'simplex',
        ];

        if ($printSides === 'both') {
            $component['back_same_as_front'] = true;
        }

        $component = $this->sanitizePrimaryComponent($component);

        $normalized = [
            'spec_version' => self::SPEC_VERSION,
            'product' => $product,
            'components' => [$component],
        ];

        foreach (['printing_ups', 'diecutting_ups', 'numbering_ups', 'pieces_per_sheet'] as $yieldKey) {
            if (array_key_exists($yieldKey, $raw) && filled($raw[$yieldKey])) {
                $normalized[$yieldKey] = $raw[$yieldKey];
            }
        }

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $services
     * @return array<string, mixed>
     */
    private function extractPrimaryComponent(array $services): array
    {
        $components = is_array($services['components'] ?? null) ? $services['components'] : [];
        foreach ($components as $component) {
            if (is_array($component) && ($component['role'] ?? 'stock') === 'stock') {
                return $component;
            }
        }

        $first = reset($components);

        return is_array($first) ? $first : ['role' => 'stock', 'print_sides' => 'one', 'front' => ['mode' => 'cmyk']];
    }

    /**
     * @param  array<int|string, mixed>  $components
     * @return list<array<string, mixed>>
     */
    private function extractSecondaryComponents(array $components): array
    {
        $skippedPrimary = false;
        $secondary = [];

        foreach ($components as $component) {
            if (! is_array($component)) {
                continue;
            }

            if (! $skippedPrimary && ($component['role'] ?? 'stock') === 'stock') {
                $skippedPrimary = true;

                continue;
            }

            $secondary[] = $component;
        }

        return $secondary;
    }

    /**
     * @param  array<string, mixed>  $component
     * @return array<string, mixed>
     */
    private function sanitizePrimaryComponent(array $component, bool $preserveInactive = false): array
    {
        $printSides = (string) ($component['print_sides'] ?? null);
        if (! in_array($printSides, self::PRINT_SIDES, true)) {
            $frontCount = (int) ($component['front_colors'] ?? 0);
            $backCount = (int) ($component['back_colors'] ?? 0);
            if ($backCount > 0) {
                $printSides = 'both';
            } elseif ($frontCount === 0 && array_key_exists('front_colors', $component)) {
                $printSides = 'unprinted';
            } else {
                $printSides = 'one';
            }
        }

        // Preserve any non-ink estimator properties on the stock component.
        $base = Arr::except($component, ['print_sides', 'front', 'back', 'back_same_as_front', 'front_colors', 'back_colors', 'printing_method']);
        $base['role'] = $base['role'] ?? 'stock';
        $base['print_sides'] = $printSides;

        if ($printSides === 'unprinted') {
            return [
                ...$base,
                'printing_method' => 'none',
                'front_colors' => 0,
                'back_colors' => 0,
            ];
        }

        $frontInput = is_array($component['front'] ?? null) ? $component['front'] : $this->inferFaceFromCount($component['front_colors'] ?? 4);
        $frontClean = $this->sanitizeFace($frontInput);
        $frontResolved = $this->resolveFace($frontClean);

        $result = [
            ...$base,
            'front' => $frontClean,
            'front_colors' => $frontResolved['count'],
        ];

        if ($printSides === 'one') {
            $result['printing_method'] = 'simplex';
            $result['back_colors'] = 0;

            return $result;
        }

        $backSame = $this->isBackSameAsFront($component['back_same_as_front'] ?? true);
        $method = ($component['printing_method'] ?? 'sheetwise') === 'work_and_turn' ? 'work_and_turn' : 'sheetwise';

        $result['printing_method'] = $method;
        $result['back_same_as_front'] = $backSame;

        if ($backSame) {
            $result['back_colors'] = $frontResolved['count'];
        } else {
            $backInput = is_array($component['back'] ?? null) ? $component['back'] : $this->inferFaceFromCount($component['back_colors'] ?? 4);
            $backClean = $this->sanitizeFace($backInput);
            $backResolved = $this->resolveFace($backClean);
            $result['back'] = $backClean;
            $result['back_colors'] = $backResolved['count'];
        }

        return $result;
    }

    private function isBackSameAsFront(mixed $value): bool
    {
        return ! in_array($value, [false, 0, '0', 'different'], true);
    }

    /**
     * @return array<string, mixed>
     */
    private function inferFaceFromCount(mixed $count): array
    {
        $colors = (int) $count;

        return $colors === 1 ? ['mode' => 'black'] : ['mode' => 'cmyk'];
    }

    /**
     * Normalize a face for form hydration, exposing `types` (`['cmyk']`, `['spot']`, or both)
     * plus `process` and `spots` arrays so the simplified 2-button UI stays in sync.
     *
     * @param  array<string, mixed>  $face
     * @return array<string, mixed>
     */
    private function faceForForm(array $face): array
    {
        $resolved = $this->resolveFace($face);
        $types = $this->extractFaceTypes($face);

        return [
            'mode' => $resolved['mode'],
            'types' => $types,
            'process' => in_array('cmyk', $types, true) ? $resolved['process'] : [],
            'spots' => in_array('spot', $types, true) ? $resolved['spots'] : [],
        ];
    }

    /**
     * @param  array<string, mixed>  $face
     * @return list<string>
     */
    private function extractFaceTypes(array $face): array
    {
        if (array_key_exists('types', $face) && is_array($face['types'])) {
            return array_values(array_intersect(['cmyk', 'spot'], $face['types']));
        }

        $mode = (string) ($face['mode'] ?? 'cmyk');
        if ($mode === 'black' || $mode === 'cmyk') {
            return ['cmyk'];
        }
        if ($mode === 'spot') {
            return ['spot'];
        }

        $types = [];
        $process = array_values(array_intersect(
            self::PROCESS_INKS,
            array_map(fn ($v): string => strtoupper(trim((string) $v)), is_array($face['process'] ?? null) ? $face['process'] : []),
        ));
        $spots = $this->normalizeSpotCodes($face['spots'] ?? []);

        if ($process !== []) {
            $types[] = 'cmyk';
        }
        if ($spots !== []) {
            $types[] = 'spot';
        }

        return $types;
    }

    /**
     * @param  array<string, mixed>  $face
     * @return array<string, mixed>
     */
    private function sanitizeFace(array $face): array
    {
        if (array_key_exists('types', $face) && is_array($face['types'])) {
            $types = array_values(array_intersect(['cmyk', 'spot'], $face['types']));
            $hasCmyk = in_array('cmyk', $types, true);
            $hasSpot = in_array('spot', $types, true);

            $process = $hasCmyk
                ? array_values(array_intersect(
                    self::PROCESS_INKS,
                    array_map(fn ($v): string => strtoupper(trim((string) $v)), is_array($face['process'] ?? null) ? $face['process'] : []),
                ))
                : [];
            $spots = $hasSpot ? $this->normalizeSpotCodes($face['spots'] ?? []) : [];

            $mode = match (true) {
                $hasCmyk && ! $hasSpot && $process === ['K'] => 'black',
                $hasCmyk && ! $hasSpot && $process === self::PROCESS_INKS => 'cmyk',
                ! $hasCmyk && $hasSpot => 'spot',
                default => 'custom',
            };

            return match ($mode) {
                'black' => ['mode' => 'black', 'types' => ['cmyk'], 'process' => ['K']],
                'cmyk' => ['mode' => 'cmyk', 'types' => ['cmyk'], 'process' => self::PROCESS_INKS],
                'spot' => ['mode' => 'spot', 'types' => ['spot'], 'spots' => $spots],
                'custom' => array_filter([
                    'mode' => 'custom',
                    'types' => $types,
                    'process' => $hasCmyk ? $process : null,
                    'spots' => $hasSpot ? $spots : null,
                ], fn (mixed $value): bool => $value !== null),
            };
        }

        $mode = (string) ($face['mode'] ?? 'cmyk');
        if (! in_array($mode, self::INK_MODES, true)) {
            $mode = 'cmyk';
        }

        return match ($mode) {
            'black' => ['mode' => 'black'],
            'cmyk' => ['mode' => 'cmyk'],
            'spot' => [
                'mode' => 'spot',
                'spots' => $this->normalizeSpotCodes($face['spots'] ?? []),
            ],
            'custom' => [
                'mode' => 'custom',
                'process' => array_values(array_intersect(
                    self::PROCESS_INKS,
                    array_map(fn ($v): string => strtoupper(trim((string) $v)), is_array($face['process'] ?? null) ? $face['process'] : []),
                )),
                'spots' => $this->normalizeSpotCodes($face['spots'] ?? []),
            ],
        };
    }

    /**
     * @param  array<string, mixed>  $face
     * @return array{mode: string, process: list<string>, spots: list<string>, inks: list<string>, count: int}
     */
    private function resolveFace(array $face): array
    {
        $clean = $this->sanitizeFace($face);
        $mode = $clean['mode'];

        $process = match ($mode) {
            'black' => ['K'],
            'cmyk' => self::PROCESS_INKS,
            'spot' => [],
            'custom' => $clean['process'] ?? [],
        };

        $spots = in_array($mode, ['spot', 'custom'], true) ? ($clean['spots'] ?? []) : [];
        $inks = [...$process, ...$spots];

        return [
            'mode' => $mode,
            'process' => $process,
            'spots' => $spots,
            'inks' => $inks,
            'count' => count($inks),
        ];
    }

    /**
     * @param  array<string, mixed>  $face
     * @return array<string, string>
     */
    private function validateFace(array $face, string $prefix, string $label): array
    {
        if (array_key_exists('types', $face) && is_array($face['types'])) {
            $types = array_values(array_intersect(['cmyk', 'spot'], $face['types']));
            if ($types === []) {
                return ["{$prefix}.types" => "{$label}: select CMYK, Pantone, or both."];
            }

            $errors = [];
            if (in_array('cmyk', $types, true)) {
                $process = array_values(array_intersect(
                    self::PROCESS_INKS,
                    array_map(fn ($v): string => strtoupper(trim((string) $v)), is_array($face['process'] ?? null) ? $face['process'] : []),
                ));
                if ($process === []) {
                    $errors["{$prefix}.process"] = "{$label}: select at least one CMYK process ink.";
                }
            }
            if (in_array('spot', $types, true)) {
                $spots = $this->normalizeSpotCodes($face['spots'] ?? []);
                if ($spots === []) {
                    $errors["{$prefix}.spots"] = "{$label}: add at least one Pantone spot code.";
                }
            }

            return $errors;
        }

        $mode = (string) ($face['mode'] ?? '');
        if (! in_array($mode, self::INK_MODES, true)) {
            return ["{$prefix}.mode" => "{$label}: select an ink mode."];
        }

        if ($mode === 'spot') {
            $spots = $this->normalizeSpotCodes($face['spots'] ?? []);
            if ($spots === []) {
                return ["{$prefix}.spots" => "{$label}: add at least one Pantone spot code."];
            }
        }

        if ($mode === 'custom') {
            $resolved = $this->resolveFace($face);
            if ($resolved['count'] === 0) {
                return ["{$prefix}.process" => "{$label}: select at least one process or spot ink."];
            }
        }

        return [];
    }

    /**
     * Collapse equal yields into one label.
     *
     * @param  array<string, mixed>  $services
     * @return array<string, string>
     */
    private function describeYields(string $jobType, array $services): array
    {
        $printUps = filled($services['printing_ups'] ?? null) ? trim((string) $services['printing_ups']) : null;
        $dieUps = $jobType !== 'vouchers' && filled($services['diecutting_ups'] ?? null) ? trim((string) $services['diecutting_ups']) : null;
        $numUps = $jobType === 'vouchers' && filled($services['numbering_ups'] ?? null) ? trim((string) $services['numbering_ups']) : null;

        $yields = [];

        if ($printUps !== null && $dieUps !== null && $printUps === $dieUps) {
            $yields['Print & die-cut ups'] = $printUps;
        } elseif ($printUps !== null && $numUps !== null && $printUps === $numUps) {
            $yields['Print & numbering ups'] = $printUps;
        } else {
            if ($printUps !== null) {
                $yields['Printing ups'] = $printUps;
            }
            if ($dieUps !== null) {
                $yields['Die-cutting ups'] = $dieUps;
            }
            if ($numUps !== null) {
                $yields['Numbering ups'] = $numUps;
            }
        }

        return $yields;
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return list<string>
     */
    private function formatLegacyOrBookForPrint(string $jobType, array $raw): array
    {
        $blockedKeys = ['commercial', 'costing_version', 'finishing', 'consumables', 'components', 'product', 'spec_version'];

        return collect($raw)
            ->except($jobType === 'books' ? $blockedKeys : [...$blockedKeys, 'typing'])
            ->map(function (mixed $service, int|string $key): ?string {
                if (is_string($service)) {
                    if (is_int($key)) {
                        return $service;
                    }

                    return filled($service) ? $this->printLabel($key).': '.$service : null;
                }

                if (is_array($service)) {
                    if (! is_int($key)) {
                        $flat = array_filter($service, fn (mixed $item): bool => is_scalar($item) && filled($item));

                        return $flat !== [] ? $this->printLabel($key).': '.implode(', ', $flat) : null;
                    }

                    return $service['name']
                        ?? $service['service']
                        ?? $service['label']
                        ?? collect($service)->filter(fn (mixed $item): bool => is_scalar($item))->implode(' - ')
                        ?: null;
                }

                if (is_bool($service)) {
                    return $service ? $this->printLabel($key) : null;
                }

                if (is_numeric($service)) {
                    return $this->printLabel($key).': '.$service;
                }

                return null;
            })
            ->filter()
            ->values()
            ->all();
    }

    private function printLabel(int|string $key): string
    {
        if (is_int($key)) {
            return 'Service';
        }

        return self::PRINT_LABELS[$key] ?? Str::of($key)->replace('_', ' ')->headline()->value();
    }
}
