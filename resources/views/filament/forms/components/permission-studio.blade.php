@php
    $statePath = $getStatePath();
    $isDisabled = $isDisabled();
    $mode = $getStudioMode();
    $roleName = $getRoleName();
    $scopeSummary = $getScopeSummary();
    $baseline = $getBaselinePermissions();
    $catalog = $getStudioCatalog();
    $lockedAbilities = $getLockedAbilities();
    $showSummaryBar = $shouldShowSummaryBar();
    $firstModule = $catalog['modules'][0]['key'] ?? 'dashboards';
@endphp

<x-dynamic-component
    :component="$getFieldWrapperView()"
    :field="$field"
>
    <div
        class="perm-studio"
        data-mode="{{ $mode }}"
        x-data="{
            state: $wire.{{ $applyStateBindingModifiers("\$entangle('{$statePath}')") }},
            baseline: @js($baseline),
            catalog: @js($catalog),
            lockedMap: Object.fromEntries(@js($lockedAbilities).map((item) => [item, true])),
            mode: @js($mode),
            isDisabled: @js($isDisabled),
            activeModule: @js($firstModule),
            search: '',
            filter: 'all',
            collapsedGroups: {},
            normalizeMap(value) {
                if (! value || Array.isArray(value) || typeof value !== 'object') {
                    return {};
                }

                const normalized = {};

                for (const [group, abilities] of Object.entries(value)) {
                    if (abilities && ! Array.isArray(abilities) && typeof abilities === 'object') {
                        normalized[group] = { ...abilities };
                    }
                }

                return normalized;
            },
            explicit(group, ability) {
                const map = this.normalizeMap(this.state);
                const val = map[group]?.[ability] ?? null;

                return val === 'allow' || val === 'deny' ? val : null;
            },
            baselineValue(group, ability) {
                return this.baseline?.[group]?.[ability] ?? 'deny';
            },
            effective(group, ability) {
                return this.explicit(group, ability) ?? this.baselineValue(group, ability);
            },
            isOverridden(group, ability) {
                const val = this.explicit(group, ability);

                if (this.mode === 'user') {
                    return val !== null;
                }

                return val !== null && val !== this.baselineValue(group, ability);
            },
            isCustomRoleAllow(group, ability) {
                return this.effective(group, ability) === 'allow';
            },
            isLocked(group, ability) {
                return Boolean(this.lockedMap[`${group}.${ability}`]);
            },
            setAbility(group, ability, decision) {
                if (this.isDisabled || (decision === 'allow' && this.isLocked(group, ability))) {
                    return;
                }

                const next = this.normalizeMap(this.state);

                if (decision === 'inherit' || decision === null) {
                    if (next[group]) {
                        delete next[group][ability];

                        if (Object.keys(next[group]).length === 0) {
                            delete next[group];
                        }
                    }

                    this.state = next;

                    return;
                }

                if (this.mode === 'role' && decision === 'deny' && this.baselineValue(group, ability) === 'deny') {
                    if (next[group]) {
                        delete next[group][ability];

                        if (Object.keys(next[group]).length === 0) {
                            delete next[group];
                        }
                    }

                    this.state = next;

                    return;
                }

                if (! next[group]) {
                    next[group] = {};
                }

                next[group][ability] = decision;
                this.state = next;
            },
            applyGroupPreset(groupKey, preset) {
                if (this.isDisabled) {
                    return;
                }

                const group = this.catalog.groups.find((item) => item.key === groupKey);

                if (! group) {
                    return;
                }

                const next = this.normalizeMap(this.state);

                if (preset === 'reset') {
                    delete next[groupKey];
                    this.state = next;

                    return;
                }

                for (const ability of group.abilities) {
                    let target = 'deny';

                    if (preset === 'all') {
                        target = this.isLocked(groupKey, ability.key) ? this.effective(groupKey, ability.key) : 'allow';
                    } else if (preset === 'read') {
                        target = ['viewAny', 'view', 'viewReceipt', 'viewPartner'].includes(ability.key)
                            ? (this.isLocked(groupKey, ability.key) ? this.effective(groupKey, ability.key) : 'allow')
                            : 'deny';
                    }

                    if (this.mode === 'role' && target === 'deny' && this.baselineValue(groupKey, ability.key) === 'deny') {
                        if (next[groupKey]) {
                            delete next[groupKey][ability.key];
                        }

                        continue;
                    }

                    if (! next[groupKey]) {
                        next[groupKey] = {};
                    }

                    next[groupKey][ability.key] = target;
                }

                if (next[groupKey] && Object.keys(next[groupKey]).length === 0) {
                    delete next[groupKey];
                }

                this.state = next;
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
                    return this.effective(groupKey, ability.key) === 'allow';
                }

                if (this.filter === 'overridden') {
                    return this.mode === 'user'
                        ? this.isOverridden(groupKey, ability.key)
                        : this.isCustomRoleAllow(groupKey, ability.key);
                }

                if (this.filter === 'sensitive') {
                    return Boolean(ability.sensitive);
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
            groupStats(groupKey) {
                const group = this.catalog.groups.find((item) => item.key === groupKey);

                if (! group) {
                    return { allowed: 0, total: 0, overridden: 0 };
                }

                let allowed = 0;
                let overridden = 0;

                for (const ability of group.abilities) {
                    if (this.effective(groupKey, ability.key) === 'allow') {
                        allowed++;
                    }

                    if (this.isOverridden(groupKey, ability.key)) {
                        overridden++;
                    }
                }

                return { allowed, total: group.abilities.length, overridden };
            },
            moduleStats(moduleKey) {
                let allowed = 0;
                let total = 0;
                let overridden = 0;

                for (const group of this.catalog.groups) {
                    if (group.module !== moduleKey) {
                        continue;
                    }

                    const stats = this.groupStats(group.key);
                    allowed += stats.allowed;
                    total += stats.total;
                    overridden += stats.overridden;
                }

                return { allowed, total, overridden };
            },
            overallStats() {
                let allowed = 0;
                let total = 0;
                let overrideAllow = 0;
                let overrideDeny = 0;

                for (const group of this.catalog.groups) {
                    for (const ability of group.abilities) {
                        total++;

                        if (this.effective(group.key, ability.key) === 'allow') {
                            allowed++;
                        }

                        const exp = this.explicit(group.key, ability.key);

                        if (this.mode === 'user') {
                            if (exp === 'allow') {
                                overrideAllow++;
                            } else if (exp === 'deny') {
                                overrideDeny++;
                            }
                        } else if (exp !== null && exp !== this.baselineValue(group.key, ability.key)) {
                            if (exp === 'allow') {
                                overrideAllow++;
                            } else {
                                overrideDeny++;
                            }
                        }
                    }
                }

                return {
                    allowed,
                    total,
                    overrideAllow,
                    overrideDeny,
                    overrideTotal: overrideAllow + overrideDeny,
                };
            },
            toggleGroupCollapsed(groupKey) {
                this.collapsedGroups[groupKey] = ! this.collapsedGroups[groupKey];
            },
            isGroupCollapsed(groupKey) {
                return ! this.hasCrossModuleQuery() && Boolean(this.collapsedGroups[groupKey]);
            },
            expandAllVisible() {
                this.collapsedGroups = {};
            },
            collapseModuleGroups() {
                const next = { ...this.collapsedGroups };

                for (const group of this.catalog.groups) {
                    if (group.module === this.activeModule) {
                        next[group.key] = true;
                    }
                }

                this.collapsedGroups = next;
            },
        }"
        x-on:keydown.window="
            if ($event.key === '/' && ! ['INPUT', 'TEXTAREA', 'SELECT'].includes(document.activeElement?.tagName)) {
                $event.preventDefault();
                $refs.searchInput?.focus();
            }
        "
    >
        @if ($scopeSummary)
            <div class="perm-studio-scope">
                <div class="perm-studio-scope-meta">
                    <span class="perm-studio-badge perm-studio-badge-indigo">
                        {{ $mode === 'user' ? 'Blueprint: ' . ($roleName ?? 'Staff') : ($roleName ?: 'Blueprint') }}
                    </span>
                    <span class="perm-studio-scope-text">{{ $scopeSummary }}</span>
                </div>
                <div class="perm-studio-scope-counts" x-data>
                    <span class="tabular-nums font-semibold text-gray-900" x-text="`${overallStats().allowed} / ${overallStats().total} allowed`"></span>
                    <template x-if="overallStats().overrideTotal > 0">
                        <span class="perm-studio-badge perm-studio-badge-amber tabular-nums"
                              x-text="mode === 'user'
                                ? `${overallStats().overrideTotal} override${overallStats().overrideTotal === 1 ? '' : 's'} (+${overallStats().overrideAllow} / -${overallStats().overrideDeny})`
                                : `${overallStats().overrideTotal} customized`">
                        </span>
                    </template>
                </div>
            </div>
        @endif

        <div class="perm-studio-toolbar">
            <div class="perm-studio-search-wrap">
                <svg class="perm-studio-search-icon" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="m15.75 15.75-3.25-3.25m1.5-3.75a5.25 5.25 0 1 1-10.5 0 5.25 5.25 0 0 1 10.5 0Z"/>
                </svg>
                <input
                    x-ref="searchInput"
                    type="search"
                    x-model="search"
                    placeholder="Search permissions, resources, or actions… (press /)"
                    aria-label="Search permissions"
                    class="perm-studio-search-input"
                    x-on:keydown.enter.prevent=""
                />
                <button
                    type="button"
                    x-cloak
                    x-show="search.length > 0"
                    x-on:click="search = ''"
                    class="perm-studio-search-clear"
                    aria-label="Clear search"
                >
                    Clear
                </button>
            </div>

            <div class="perm-studio-filters" role="group" aria-label="Filter permissions">
                <button
                    type="button"
                    x-on:click="filter = 'all'"
                    class="perm-studio-filter-pill"
                    x-bind:class="filter === 'all' ? 'is-active' : ''"
                >
                    All
                </button>
                <button
                    type="button"
                    x-on:click="filter = 'allowed'"
                    class="perm-studio-filter-pill"
                    x-bind:class="filter === 'allowed' ? 'is-active' : ''"
                >
                    Allowed
                </button>
                <button
                    type="button"
                    x-on:click="filter = 'overridden'"
                    class="perm-studio-filter-pill"
                    x-bind:class="filter === 'overridden' ? 'is-active' : ''"
                    x-text="mode === 'user' ? 'Overridden' : 'Granted'"
                ></button>
                <button
                    type="button"
                    x-on:click="filter = 'sensitive'"
                    class="perm-studio-filter-pill"
                    x-bind:class="filter === 'sensitive' ? 'is-active' : ''"
                >
                    Sensitive
                </button>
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
                                <span class="perm-studio-dot" title="Contains custom rules"></span>
                            </template>
                        </div>
                        <span
                            class="perm-studio-rail-count tabular-nums"
                            x-text="`${moduleStats(@js($module['key'])).allowed}/${moduleStats(@js($module['key'])).total}`"
                        ></span>
                    </button>
                @endforeach
            </aside>

            <div class="perm-studio-canvas">
                <div class="perm-studio-canvas-header" x-show="! hasCrossModuleQuery()">
                    @foreach ($catalog['modules'] as $module)
                        <div x-show="activeModule === @js($module['key'])" class="perm-studio-module-banner">
                            <div>
                                <h3 class="perm-studio-module-title">{{ $module['label'] }}</h3>
                                <p class="perm-studio-module-desc">{{ $module['description'] }}</p>
                            </div>
                            <div class="perm-studio-module-actions">
                                <button type="button" x-on:click="expandAllVisible()" class="perm-studio-text-btn">Expand all</button>
                                <span class="text-gray-300">·</span>
                                <button type="button" x-on:click="collapseModuleGroups()" class="perm-studio-text-btn">Collapse all</button>
                            </div>
                        </div>
                    @endforeach
                </div>

                <div class="perm-studio-query-banner" x-cloak x-show="hasCrossModuleQuery()">
                    <span class="text-xs font-medium text-gray-600">
                        Showing matching permissions across all modules
                        (<span class="font-semibold text-gray-900 tabular-nums" x-text="visibleGroupsCount()"></span> resources)
                    </span>
                    <button
                        type="button"
                        x-on:click="search = ''; filter = 'all'"
                        class="perm-studio-text-btn"
                    >
                        Reset view
                    </button>
                </div>

                <div x-cloak x-show="visibleGroupsCount() === 0" class="perm-studio-empty" role="status">
                    No matching permissions.
                </div>

                <div class="perm-studio-cards">
                    @foreach ($catalog['groups'] as $group)
                        @php
                            $crudAbilities = array_values(array_filter($group['abilities'], fn (array $a): bool => $a['kind'] === 'crud'));
                            $workflowAbilities = array_values(array_filter($group['abilities'], fn (array $a): bool => $a['kind'] !== 'crud'));
                        @endphp
                        <section
                            class="perm-studio-card"
                            x-show="isGroupVisible(@js($group['key']), @js($group['module']))"
                            x-bind:class="groupStats(@js($group['key'])).overridden > 0 ? 'has-overrides' : ''"
                        >
                            <header class="perm-studio-card-head">
                                <button
                                    type="button"
                                    class="perm-studio-card-toggle"
                                    x-on:click="toggleGroupCollapsed(@js($group['key']))"
                                >
                                    <svg
                                        class="perm-studio-chevron"
                                        x-bind:class="isGroupCollapsed(@js($group['key'])) ? '-rotate-90' : ''"
                                        viewBox="0 0 20 20"
                                        fill="currentColor"
                                        aria-hidden="true"
                                    >
                                        <path fill-rule="evenodd" d="M5.22 8.22a.75.75 0 0 1 1.06 0L10 11.94l3.72-3.72a.75.75 0 1 1 1.06 1.06l-4.25 4.25a.75.75 0 0 1-1.06 0L5.22 9.28a.75.75 0 0 1 0-1.06Z" clip-rule="evenodd"/>
                                    </svg>
                                    <div class="min-w-0 text-left">
                                        <div class="flex flex-wrap items-center gap-2">
                                            <h4 class="perm-studio-card-title">{{ $group['label'] }}</h4>
                                            <span
                                                class="perm-studio-pill tabular-nums"
                                                x-bind:class="groupStats(@js($group['key'])).allowed > 0 ? 'is-allowed' : 'is-neutral'"
                                                x-text="`${groupStats(@js($group['key'])).allowed}/${groupStats(@js($group['key'])).total} allowed`"
                                            ></span>
                                            @if ($mode === 'user')
                                                <template x-if="groupStats(@js($group['key'])).overridden > 0">
                                                    <span
                                                        class="perm-studio-pill is-override tabular-nums"
                                                        x-text="`${groupStats(@js($group['key'])).overridden} override${groupStats(@js($group['key'])).overridden === 1 ? '' : 's'}`"
                                                    ></span>
                                                </template>
                                            @endif
                                        </div>
                                        @if ($group['description'] !== '')
                                            <p class="perm-studio-card-desc">{{ $group['description'] }}</p>
                                        @endif
                                    </div>
                                </button>

                                @if (! $isDisabled)
                                    <div class="perm-studio-card-quick">
                                        <button type="button" x-on:click="applyGroupPreset(@js($group['key']), 'all')" class="perm-studio-quick-btn">Allow all</button>
                                        @if ($mode === 'role')
                                            <button type="button" x-on:click="applyGroupPreset(@js($group['key']), 'read')" class="perm-studio-quick-btn">View only</button>
                                            <button type="button" x-on:click="applyGroupPreset(@js($group['key']), 'none')" class="perm-studio-quick-btn">Deny all</button>
                                        @else
                                            <button type="button" x-on:click="applyGroupPreset(@js($group['key']), 'reset')" class="perm-studio-quick-btn">Reset</button>
                                            <button type="button" x-on:click="applyGroupPreset(@js($group['key']), 'none')" class="perm-studio-quick-btn">Deny all</button>
                                        @endif
                                    </div>
                                @endif
                            </header>

                            <div class="perm-studio-card-body" x-show="! isGroupCollapsed(@js($group['key']))">
                                @if ($crudAbilities !== [])
                                    <div class="perm-studio-section-block">
                                        <div class="perm-studio-sublabel">Standard Access</div>
                                        <div class="perm-studio-grid">
                                            @foreach ($crudAbilities as $ability)
                                                @include('filament.forms.components.partials.permission-ability-row', [
                                                    'groupKey' => $group['key'],
                                                    'ability' => $ability,
                                                    'mode' => $mode,
                                                    'isDisabled' => $isDisabled,
                                                ])
                                            @endforeach
                                        </div>
                                    </div>
                                @endif

                                @if ($workflowAbilities !== [])
                                    <div class="perm-studio-section-block">
                                        <div class="perm-studio-sublabel">{{ $crudAbilities !== [] ? 'Workflow & Special Permissions' : 'Capabilities' }}</div>
                                        <div class="perm-studio-grid">
                                            @foreach ($workflowAbilities as $ability)
                                                @include('filament.forms.components.partials.permission-ability-row', [
                                                    'groupKey' => $group['key'],
                                                    'ability' => $ability,
                                                    'mode' => $mode,
                                                    'isDisabled' => $isDisabled,
                                                ])
                                            @endforeach
                                        </div>
                                    </div>
                                @endif
                            </div>
                        </section>
                    @endforeach
                </div>
            </div>
        </div>

        @if ($showSummaryBar)
            <div class="perm-studio-footer">
                <div class="perm-studio-footer-stats">
                    <span>
                        Effective access:
                        <strong class="tabular-nums text-gray-900" x-text="`${overallStats().allowed} / ${overallStats().total}`"></strong>
                        capabilities
                    </span>
                    <template x-if="mode === 'user'">
                        <span>
                            · Personal overrides:
                            <strong class="tabular-nums text-gray-900" x-text="overallStats().overrideTotal"></strong>
                            <span class="text-gray-500 tabular-nums" x-show="overallStats().overrideTotal > 0"
                                  x-text="`(+${overallStats().overrideAllow} allow, -${overallStats().overrideDeny} deny)`"></span>
                        </span>
                    </template>
                </div>
                @if ($mode === 'user' && ! $isDisabled)
                    <button
                        type="button"
                        x-show="overallStats().overrideTotal > 0"
                        x-on:click="state = {}"
                        class="perm-studio-text-btn"
                    >
                        Clear all overrides
                    </button>
                @endif
            </div>
        @endif
    </div>
</x-dynamic-component>
