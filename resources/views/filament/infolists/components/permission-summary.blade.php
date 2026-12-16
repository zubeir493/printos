@php
    $payload = $getSummaryPayload();
    $isAdmin = $payload['isAdmin'];
    $roleName = $payload['roleName'];
    $scopeSummary = $payload['scopeSummary'];
    $catalog = $payload['catalog'];
    $baseline = $payload['baseline'];
    $overrides = $payload['overrides'];
    $effective = $payload['effective'];
    $firstModule = $catalog['modules'][0]['key'] ?? 'dashboards';
@endphp

<x-dynamic-component
    :component="$getEntryWrapperView()"
    :entry="$entry"
>
    @if ($isAdmin)
        <div class="perm-studio-scope">
            <div class="perm-studio-scope-meta">
                <span class="perm-studio-badge perm-studio-badge-indigo">{{ $roleName }}</span>
                <span class="perm-studio-scope-text">{{ $scopeSummary }}</span>
            </div>
            <span class="perm-studio-badge perm-studio-badge-success">Full administrator access</span>
        </div>
    @else
        <div
            class="perm-studio"
            x-data="{
                catalog: @js($catalog),
                baseline: @js($baseline),
                overrides: @js($overrides),
                effective: @js($effective),
                activeModule: @js($firstModule),
                search: '',
                filter: 'all',
                effectiveValue(group, ability) {
                    return this.effective?.[group]?.[ability] ?? 'deny';
                },
                overrideValue(group, ability) {
                    const val = this.overrides?.[group]?.[ability] ?? null;

                    return val === 'allow' || val === 'deny' ? val : null;
                },
                searchTokens() {
                    return this.search.trim().toLowerCase().split(/\s+/).filter(Boolean);
                },
                hasCrossModuleQuery() {
                    return this.searchTokens().length > 0 || this.filter !== 'all';
                },
                matchesSearch(group, ability) {
                    const tokens = this.searchTokens();

                    if (tokens.length === 0) {
                        return true;
                    }

                    const haystack = `${group.label} ${group.description} ${ability.label}`.toLowerCase();

                    return tokens.every((token) => haystack.includes(token));
                },
                matchesFilter(groupKey, ability) {
                    if (this.filter === 'allowed') {
                        return this.effectiveValue(groupKey, ability.key) === 'allow';
                    }

                    if (this.filter === 'overridden') {
                        return this.overrideValue(groupKey, ability.key) !== null;
                    }

                    return true;
                },
                isAbilityVisible(groupKey, abilityKey) {
                    const group = this.catalog.groups.find((item) => item.key === groupKey);

                    if (! group) {
                        return false;
                    }

                    const ability = group.abilities.find((item) => item.key === abilityKey);

                    if (! ability) {
                        return false;
                    }

                    return this.matchesSearch(group, ability) && this.matchesFilter(groupKey, ability);
                },
                isGroupVisible(groupKey, moduleKey) {
                    if (! this.hasCrossModuleQuery() && this.activeModule !== moduleKey) {
                        return false;
                    }

                    const group = this.catalog.groups.find((item) => item.key === groupKey);

                    if (! group) {
                        return false;
                    }

                    return group.abilities.some((ability) => this.matchesSearch(group, ability) && this.matchesFilter(groupKey, ability));
                },
                visibleGroupsCount() {
                    return this.catalog.groups.filter((group) => this.isGroupVisible(group.key, group.module)).length;
                },
                moduleStats(moduleKey) {
                    let allowed = 0;
                    let total = 0;
                    let overridden = 0;

                    for (const group of this.catalog.groups) {
                        if (group.module !== moduleKey) {
                            continue;
                        }

                        for (const ability of group.abilities) {
                            total++;

                            if (this.effectiveValue(group.key, ability.key) === 'allow') {
                                allowed++;
                            }

                            if (this.overrideValue(group.key, ability.key) !== null) {
                                overridden++;
                            }
                        }
                    }

                    return { allowed, total, overridden };
                },
                overallStats() {
                    let allowed = 0;
                    let total = 0;
                    let overridden = 0;

                    for (const group of this.catalog.groups) {
                        for (const ability of group.abilities) {
                            total++;

                            if (this.effectiveValue(group.key, ability.key) === 'allow') {
                                allowed++;
                            }

                            if (this.overrideValue(group.key, ability.key) !== null) {
                                overridden++;
                            }
                        }
                    }

                    return { allowed, total, overridden };
                },
            }"
        >
            <div class="perm-studio-scope">
                <div class="perm-studio-scope-meta">
                    <span class="perm-studio-badge perm-studio-badge-indigo">Blueprint: {{ $roleName }}</span>
                    <span class="perm-studio-scope-text">{{ $scopeSummary }}</span>
                </div>
                <div class="perm-studio-scope-counts">
                    <span class="tabular-nums font-semibold text-gray-900" x-text="`${overallStats().allowed} / ${overallStats().total} allowed`"></span>
                    <template x-if="overallStats().overridden > 0">
                        <span class="perm-studio-badge perm-studio-badge-amber tabular-nums"
                              x-text="`${overallStats().overridden} override${overallStats().overridden === 1 ? '' : 's'}`"></span>
                    </template>
                </div>
            </div>

            <div class="perm-studio-toolbar">
                <div class="perm-studio-search-wrap">
                    <svg class="perm-studio-search-icon" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="m15.75 15.75-3.25-3.25m1.5-3.75a5.25 5.25 0 1 1-10.5 0 5.25 5.25 0 0 1 10.5 0Z"/>
                    </svg>
                    <input
                        type="search"
                        x-model="search"
                        placeholder="Search effective permissions…"
                        aria-label="Search permissions"
                        class="perm-studio-search-input"
                    />
                    <button
                        type="button"
                        x-cloak
                        x-show="search.length > 0"
                        x-on:click="search = ''"
                        class="perm-studio-search-clear"
                    >
                        Clear
                    </button>
                </div>

                <div class="perm-studio-filters">
                    <button type="button" x-on:click="filter = 'all'" class="perm-studio-filter-pill" x-bind:class="filter === 'all' ? 'is-active' : ''">All</button>
                    <button type="button" x-on:click="filter = 'allowed'" class="perm-studio-filter-pill" x-bind:class="filter === 'allowed' ? 'is-active' : ''">Allowed</button>
                    <button type="button" x-on:click="filter = 'overridden'" class="perm-studio-filter-pill" x-bind:class="filter === 'overridden' ? 'is-active' : ''">Overridden</button>
                </div>
            </div>

            <div class="perm-studio-workspace">
                <aside class="perm-studio-rail" aria-label="Permission modules">
                    @foreach ($catalog['modules'] as $module)
                        <button
                            type="button"
                            x-on:click="activeModule = @js($module['key']); if (hasCrossModuleQuery()) { search = ''; filter = 'all'; }"
                            class="perm-studio-rail-item"
                            x-bind:class="! hasCrossModuleQuery() && activeModule === @js($module['key']) ? 'is-active' : ''"
                        >
                            <div class="perm-studio-rail-main">
                                <span class="perm-studio-rail-label">{{ $module['label'] }}</span>
                                <template x-if="moduleStats(@js($module['key'])).overridden > 0">
                                    <span class="perm-studio-dot"></span>
                                </template>
                            </div>
                            <span class="perm-studio-rail-count tabular-nums" x-text="`${moduleStats(@js($module['key'])).allowed}/${moduleStats(@js($module['key'])).total}`"></span>
                        </button>
                    @endforeach
                </aside>

                <div class="perm-studio-canvas">
                    <div x-cloak x-show="visibleGroupsCount() === 0" class="perm-studio-empty" role="status">
                        No matching permissions.
                    </div>

                    <div class="perm-studio-cards">
                        @foreach ($catalog['groups'] as $group)
                            <section class="perm-studio-card" x-show="isGroupVisible(@js($group['key']), @js($group['module']))">
                                <header class="perm-studio-card-head">
                                    <div class="min-w-0">
                                        <h4 class="perm-studio-card-title">{{ $group['label'] }}</h4>
                                        @if ($group['description'] !== '')
                                            <p class="perm-studio-card-desc">{{ $group['description'] }}</p>
                                        @endif
                                    </div>
                                </header>
                                <div class="perm-studio-card-body">
                                    <div class="perm-studio-grid">
                                        @foreach ($group['abilities'] as $ability)
                                            @php
                                                $override = $overrides[$group['key']][$ability['key']] ?? null;
                                                $isAllowed = ($effective[$group['key']][$ability['key']] ?? 'deny') === 'allow';
                                                $statusLabel = match (true) {
                                                    $override === 'allow' => 'Allowed by override',
                                                    $override === 'deny' => 'Denied by override',
                                                    $isAllowed => 'Allowed by blueprint',
                                                    default => 'Denied by blueprint',
                                                };
                                                $statusClass = match (true) {
                                                    $override === 'allow' => 'is-override-allow',
                                                    $override === 'deny' => 'is-override-deny',
                                                    $isAllowed => 'is-role-allow',
                                                    default => 'is-role-deny',
                                                };
                                            @endphp
                                            <div class="perm-studio-summary-row" x-show="isAbilityVisible(@js($group['key']), @js($ability['key']))">
                                                <span class="perm-studio-row-label">{{ $ability['label'] }}</span>
                                                <span class="perm-studio-status-badge {{ $statusClass }}">{{ $statusLabel }}</span>
                                            </div>
                                        @endforeach
                                    </div>
                                </div>
                            </section>
                        @endforeach
                    </div>
                </div>
            </div>
        </div>
    @endif
</x-dynamic-component>
