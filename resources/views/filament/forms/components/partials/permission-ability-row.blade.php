<div
    class="perm-studio-row"
    x-show="isAbilityVisible(@js($groupKey), @js($ability['key']))"
    x-bind:class="{
        'is-overridden': isOverridden(@js($groupKey), @js($ability['key'])),
        'is-allowed-row': effective(@js($groupKey), @js($ability['key'])) === 'allow',
    }"
>
    <div class="perm-studio-row-info">
        <div class="perm-studio-row-title-line">
            <span class="perm-studio-row-label">{{ $ability['label'] }}</span>
            @if ($ability['sensitive'])
                <span class="perm-studio-sensitive-tag" title="High-impact financial, approval, or deletion capability">Sensitive</span>
            @endif
        </div>
        @if ($mode === 'user')
            <div class="perm-studio-row-hint">
                <span
                    x-text="explicit(@js($groupKey), @js($ability['key'])) === null
                        ? (baselineValue(@js($groupKey), @js($ability['key'])) === 'allow' ? 'Inherited · Allowed by blueprint' : 'Inherited · Denied by blueprint')
                        : (explicit(@js($groupKey), @js($ability['key'])) === 'allow' ? 'Override · Allowed for user' : 'Override · Denied for user')"
                ></span>
            </div>
        @endif
    </div>

    <div class="perm-studio-segmented" role="radiogroup" aria-label="{{ $ability['label'] }}">
        @if ($mode === 'user')
            <button
                type="button"
                role="radio"
                @disabled($isDisabled)
                x-on:click="setAbility(@js($groupKey), @js($ability['key']), 'inherit')"
                x-bind:aria-checked="explicit(@js($groupKey), @js($ability['key'])) === null"
                class="perm-studio-seg-btn"
                x-bind:class="explicit(@js($groupKey), @js($ability['key'])) === null
                    ? (baselineValue(@js($groupKey), @js($ability['key'])) === 'allow' ? 'is-inherit-allow' : 'is-inherit-deny')
                    : ''"
                x-text="baselineValue(@js($groupKey), @js($ability['key'])) === 'allow' ? 'Role: Allow' : 'Role: Deny'"
            ></button>
        @endif

        <button
            type="button"
            role="radio"
            @disabled($isDisabled)
            x-bind:disabled="isDisabled || isLocked(@js($groupKey), @js($ability['key']))"
            x-bind:title="isLocked(@js($groupKey), @js($ability['key'])) ? 'Locked: your own account does not hold this permission' : null"
            x-on:click="setAbility(@js($groupKey), @js($ability['key']), 'allow')"
            x-bind:aria-checked="mode === 'user'
                ? explicit(@js($groupKey), @js($ability['key'])) === 'allow'
                : effective(@js($groupKey), @js($ability['key'])) === 'allow'"
            class="perm-studio-seg-btn"
            x-bind:class="[
                (mode === 'user'
                    ? explicit(@js($groupKey), @js($ability['key'])) === 'allow'
                    : effective(@js($groupKey), @js($ability['key'])) === 'allow')
                    ? 'is-allow'
                    : '',
                isLocked(@js($groupKey), @js($ability['key'])) ? 'opacity-40 cursor-not-allowed' : ''
            ]"
        >
            Allow
        </button>

        <button
            type="button"
            role="radio"
            @disabled($isDisabled)
            x-on:click="setAbility(@js($groupKey), @js($ability['key']), 'deny')"
            x-bind:aria-checked="mode === 'user'
                ? explicit(@js($groupKey), @js($ability['key'])) === 'deny'
                : effective(@js($groupKey), @js($ability['key'])) === 'deny'"
            class="perm-studio-seg-btn"
            x-bind:class="(mode === 'user'
                ? explicit(@js($groupKey), @js($ability['key'])) === 'deny'
                : effective(@js($groupKey), @js($ability['key'])) === 'deny')
                ? 'is-deny'
                : ''"
        >
            Deny
        </button>
    </div>
</div>
