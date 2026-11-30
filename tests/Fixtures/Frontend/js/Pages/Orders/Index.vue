<script setup>
defineProps({ orders: Array, filters: Object })
</script>

<template>
    <ul>
        <li v-for="order in orders" :key="order.id">{{ order.id }}</li>
    </ul>
</template>
