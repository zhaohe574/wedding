<template>
    <header class="layout-header">
        <div class="header-contain">
            <Logo class="header-logo" />
            <Navbar class="header-nav" />
            <Search class="header-search" />
            <NuxtLink to="/wedding-prep" class="header-soundpad header-soundpad--prep">
                新人备婚台
            </NuxtLink>
            <NuxtLink to="/wedding-soundpad" class="header-soundpad">
                现场音控台
            </NuxtLink>
        </div>
    </header>
</template>
<script lang="ts" setup>
import Search from './search.vue'
import Logo from './logo.vue'
import Navbar from './navbar.vue'
</script>

<style lang="scss" scoped>
.layout-header {
    position: sticky;
    top: 0;
    z-index: 20;
    width: 100%;
    height: var(--header-height, 72px);
    background: rgba(17, 14, 12, 0.94);
    backdrop-filter: blur(12px);
    -webkit-backdrop-filter: blur(12px);
    border-bottom: 1px solid var(--pc-line-strong);

    .header-contain {
        max-width: 1120px;
        width: 100%;
        height: 100%;
        margin: 0 auto;
        padding: 0 24px;
        box-sizing: border-box;
        display: flex;
        align-items: center;
        gap: 24px;
    }

    .header-logo {
        flex: none;
    }

    .header-nav {
        flex: 1;
        min-width: 0;
    }

    .header-search {
        flex: none;
    }

    .header-soundpad {
        flex: none;
        display: inline-flex;
        align-items: center;
        padding: 8px 16px;
        font-size: 13px;
        font-weight: 500;
        letter-spacing: 0.04em;
        white-space: nowrap;
        color: var(--pc-gold);
        text-decoration: none;
        background: rgba(214, 178, 110, 0.06);
        border: 1px solid var(--pc-line-strong);
        border-radius: 999px;
        transition:
            color var(--dur-fast) var(--ease-out),
            border-color var(--dur-fast) var(--ease-out),
            background var(--dur-fast) var(--ease-out);

        &:hover {
            color: var(--pc-ink);
            background: rgba(214, 178, 110, 0.14);
            border-color: var(--pc-gold);
        }
    }

    .header-soundpad--prep {
        margin-right: -10px;
    }
}

@media (max-width: 760px) {
    .layout-header {
        .header-soundpad {
            padding: 7px 12px;
            font-size: 12px;
        }
    }
}

@media (max-width: 560px) {
    .layout-header {
        .header-contain {
            gap: 12px;
            padding: 0 16px;
        }

        .header-logo :deep(.header-brand__name) {
            display: none;
        }

        .header-soundpad {
            padding: 6px 10px;
        }
    }
}
</style>
