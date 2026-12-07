<template>
    <span class="staff-badge-pill" :class="[pillClass, sizeClass, { 'is-muted': muted }]">
        <svg
            v-if="resolvedIcon === 'crown'"
            class="staff-badge-pill__icon"
            width="13"
            height="13"
            viewBox="0 0 16 16"
            aria-hidden="true"
            focusable="false"
        >
            <path
                d="M2 5.1l2.7 2.2L8 3.1l3.3 4.2L14 5.1v6.3H2V5.1z"
                fill="currentColor"
            />
        </svg>
        <svg
            v-else-if="resolvedIcon === 'star'"
            class="staff-badge-pill__icon"
            width="12"
            height="12"
            viewBox="0 0 16 16"
            aria-hidden="true"
            focusable="false"
        >
            <path
                d="M8 1.4l1.86 3.86 4.14.58-3.02 2.96.75 4.2L8 10.9 4.27 13l.75-4.2L2 5.84l4.14-.58z"
                fill="currentColor"
            />
        </svg>
        <svg
            v-else-if="resolvedIcon === 'medal'"
            class="staff-badge-pill__icon"
            width="12"
            height="12"
            viewBox="0 0 16 16"
            aria-hidden="true"
            focusable="false"
        >
            <path d="M4.7 1.3h2.1L8 5.4 6.3 6.1 4.7 1.3z" fill="currentColor" />
            <path d="M11.3 1.3H9.2L8 5.4l1.7.7 1.6-4.8z" fill="currentColor" />
            <path d="M8 5.5a3.75 3.75 0 100 7.5 3.75 3.75 0 000-7.5z" fill="currentColor" />
        </svg>
        <svg
            v-else-if="resolvedIcon === 'shield'"
            class="staff-badge-pill__icon"
            width="12"
            height="12"
            viewBox="0 0 16 16"
            aria-hidden="true"
            focusable="false"
        >
            <path
                d="M8 1.4l5 1.8v4.1c0 3-2.1 5.5-5 7.3-2.9-1.8-5-4.3-5-7.3V3.2l5-1.8z"
                fill="currentColor"
            />
        </svg>
        <svg
            v-else-if="resolvedIcon === 'fire'"
            class="staff-badge-pill__icon"
            width="12"
            height="12"
            viewBox="0 0 16 16"
            aria-hidden="true"
            focusable="false"
        >
            <path
                d="M8.4 1.2c.5 2.3.2 3.6-.3 4.8-.5-.5-.9-1.1-1.2-1.9C5.3 6.3 3.4 8.1 3.4 10.3a4.6 4.6 0 009.2 0c0-2.8-2.1-5-4.2-9.1z"
                fill="currentColor"
            />
        </svg>
        <svg
            v-else-if="resolvedIcon === 'sparkles'"
            class="staff-badge-pill__icon"
            width="12"
            height="12"
            viewBox="0 0 16 16"
            aria-hidden="true"
            focusable="false"
        >
            <path d="M6.4 1.3l1.1 3 3 1.1-3 1.1-1.1 3-1.1-3-3-1.1 3-1.1z" fill="currentColor" />
            <path d="M11.8 8.8l.7 1.9 1.9.7-1.9.7-.7 1.9-.7-1.9-1.9-.7 1.9-.7z" fill="currentColor" />
        </svg>
        <svg
            v-else-if="resolvedIcon === 'leader'"
            class="staff-badge-pill__icon"
            width="12"
            height="12"
            viewBox="0 0 16 16"
            aria-hidden="true"
            focusable="false"
        >
            <path
                d="M3 5.4l2.2 1.8L8 4l2.8 3.2L13 5.4v5.2H3V5.4z"
                fill="currentColor"
            />
        </svg>
        <span class="staff-badge-pill__label">{{ label }}</span>
    </span>
</template>

<script lang="ts" setup name="StaffBadgePill">
const props = withDefaults(
    defineProps<{
        kind?: 'admin' | 'team'
        label: string
        styleKey?: string
        iconKey?: '' | 'crown' | 'star' | 'medal' | 'shield' | 'fire' | 'sparkles'
        teamRole?: 'leader' | 'member'
        size?: 'sm' | 'md'
        muted?: boolean
    }>(),
    {
        kind: 'admin',
        styleKey: 'obsidian_gold',
        iconKey: '',
        teamRole: 'member',
        size: 'sm',
        muted: false
    }
)

const STYLE_KEYS = [
    'obsidian_gold',
    'champagne_filled',
    'champagne_outline',
    'jade_seal',
    'cinnabar_warm',
    'ivory_minimal'
] as const

const isTeamLeader = computed(() => props.kind === 'team' && props.teamRole === 'leader')

const pillClass = computed(() => {
    if (props.kind === 'team') {
        return isTeamLeader.value ? 'is-team-leader' : 'is-team-member'
    }
    const key = STYLE_KEYS.includes(props.styleKey as (typeof STYLE_KEYS)[number])
        ? props.styleKey
        : 'obsidian_gold'
    return `is-${key}`
})

const sizeClass = computed(() => (props.size === 'md' ? 'is-md' : 'is-sm'))

const resolvedIcon = computed(() => {
    if (props.kind === 'team') {
        return isTeamLeader.value ? 'leader' : ''
    }
    return props.iconKey || ''
})
</script>

<style lang="scss" scoped>
.staff-badge-pill {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    max-width: 100%;
    border: 1px solid transparent;
    border-radius: 999px;
    line-height: 1.2;
    white-space: nowrap;
    vertical-align: middle;
    transition: opacity 0.2s ease;
}

.staff-badge-pill.is-sm {
    padding: 2px 8px;
    font-size: 11px;
}

.staff-badge-pill.is-md {
    padding: 4px 11px;
    font-size: 12.5px;
}

.staff-badge-pill.is-muted {
    opacity: 0.55;
}

.staff-badge-pill__icon {
    flex: none;
}

.staff-badge-pill__label {
    overflow: hidden;
    text-overflow: ellipsis;
}

/* 官方头衔视觉风格 */
.staff-badge-pill.is-obsidian_gold {
    background-color: #1b1814;
    background-image: linear-gradient(135deg, #26211c 0%, #14110f 100%);
    color: #e5cca0;
    border-color: rgba(217, 190, 130, 0.48);
}

.staff-badge-pill.is-champagne_filled {
    background-color: #c6a15b;
    color: #181614;
    border-color: #b79149;
}

.staff-badge-pill.is-champagne_outline {
    background-color: #f5eddd;
    color: #8a6424;
    border-color: #d5c4a6;
}

.staff-badge-pill.is-jade_seal {
    background-color: #eaf0ea;
    color: #48644b;
    border-color: #b9c6ba;
}

.staff-badge-pill.is-cinnabar_warm {
    background-color: #fbeae7;
    color: #a33b2c;
    border-color: #e1b5af;
}

.staff-badge-pill.is-ivory_minimal {
    background-color: #f3ede1;
    color: #5a554e;
    border-color: #d8c9ad;
}

/* 服务团队身份 */
.staff-badge-pill.is-team-leader {
    background-color: #faf0dc;
    color: #8a5a16;
    border-color: #d8c3a1;
    font-weight: 600;
}

.staff-badge-pill.is-team-member {
    background-color: #f0ece4;
    color: #605a51;
    border-color: #c5c0b8;
}

@media (forced-colors: active) {
    .staff-badge-pill {
        border: 1px solid ButtonText;
    }
}
</style>
