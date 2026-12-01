<script setup>
import { computed } from 'vue'
import { eventResults, orderStatuses, paymentStatuses } from '../domain/operations.js'

const props = defineProps({ status: String })
const tones = {
  delivered: 'green', paid: 'green', applied: 'green',
  shipped: 'blue', ready_to_ship: 'blue', processing: 'blue',
  pending: 'amber', pending_dependency: 'amber', retry_scheduled: 'amber', unknown: 'amber',
  cancelled: 'red', rejected: 'red', failed_permanent: 'red', error: 'red',
}
const label = computed(() => orderStatuses[props.status] || paymentStatuses[props.status] || eventResults[props.status] || props.status)
</script>

<template>
  <span class="status-badge" :class="tones[status] || 'gray'"><i aria-hidden="true"></i>{{ label }}</span>
</template>
