<template>
    <div
        class="help-trigger h-full cursor-pointer flex items-center px-2"
        :class="{ 'is-active': isActive }"
        @click="openHelp"
    >
        <icon :size="16" name="el-icon-QuestionFilled" />
    </div>
</template>

<script setup lang="ts">
import { getMenuPath } from '@/router'

const route = useRoute()
const router = useRouter()

const targetPath = computed(() => getMenuPath('page.help.center') || '/help-center')

const isActive = computed(
    () => route.path === targetPath.value || route.meta?.menuKey === 'page.help.center'
)

const openHelp = () => {
    if (route.path !== targetPath.value) {
        router.push(targetPath.value)
    }
}
</script>

<style lang="scss" scoped>
.help-trigger {
    color: var(--admin-color-muted);
    transition: color 0.15s ease;

    &:hover,
    &.is-active {
        color: var(--el-color-primary);
    }
}
</style>
