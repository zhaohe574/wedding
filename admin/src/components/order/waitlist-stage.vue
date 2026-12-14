<template>
    <el-tag :type="row.stage === 'booked' ? 'success' : row.stage === 'verify' ? 'warning' : 'info'">
        {{ row.stage_text }}
    </el-tag>
    <div v-if="row.order_id" class="text-xs">订单 #{{ row.order_id }}</div>
    <div v-if="row.has_reservation" class="text-xs">
        {{ row.reserved_until ? '预留至 ' + new Date(row.reserved_until * 1000).toLocaleString() : '预留截止待核实' }}
    </div>
</template>
<script setup lang="ts">
import type { WaitlistProgress } from '@shared/contracts'
defineProps<{ row: WaitlistProgress }>()
</script>
