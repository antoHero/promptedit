<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { reactive } from 'vue';

type Figures = {
    succeeded: number;
    failed: number;
    credit_spend: string;
    credit_spend_exact: string;
    provider_cost: string;
    profit: string;
    profit_exact: string;
};

const props = defineProps<{
    filters: { from: string; to: string; user_id: number | null };
    days: (Figures & { day: string })[];
    users: (Figures & { user_id: number; name: string; email: string })[];
    totals: Figures;
    user_options: { id: number; name: string; email: string }[];
}>();

const form = reactive({ from: props.filters.from, to: props.filters.to, user_id: props.filters.user_id ?? '' });

function apply() {
    router.get(
        '/admin/report',
        Object.fromEntries(Object.entries(form).filter(([, value]) => value !== '' && value !== null)),
        { preserveState: true, preserveScroll: true },
    );
}
</script>

<template>
    <Head title="Spend report" />

    <div>
        <div class="mx-auto max-w-5xl space-y-8 p-6">
            <div>
                <h1 class="text-xl font-semibold">Spend report</h1>
                <p class="text-sm text-muted-foreground">
                    Days are UTC and use the completion date, like Pixelforge’s usage report. Provider cost is exact; hover the other
                    figures for exact values.
                </p>
            </div>

            <form class="flex flex-wrap items-end gap-4" @submit.prevent="apply">
                <label class="text-sm">From <input v-model="form.from" type="date" class="ml-1 rounded-md border bg-transparent p-1.5" /></label>
                <label class="text-sm">To <input v-model="form.to" type="date" class="ml-1 rounded-md border bg-transparent p-1.5" /></label>
                <label class="text-sm">
                    User
                    <select v-model="form.user_id" class="ml-1 rounded-md border bg-transparent p-1.5">
                        <option value="">All users</option>
                        <option v-for="user in user_options" :key="user.id" :value="user.id">{{ user.name }} ({{ user.email }})</option>
                    </select>
                </label>
                <button type="submit" class="rounded-md bg-black px-3 py-1.5 text-sm text-white dark:bg-white dark:text-black">Apply</button>
            </form>

            <section class="grid grid-cols-2 gap-4 sm:grid-cols-4">
                <div class="rounded-md border p-3">
                    <p class="text-xs text-muted-foreground">Credit spend (charged to users)</p>
                    <p class="text-lg font-semibold" :title="'$' + totals.credit_spend_exact">${{ totals.credit_spend }}</p>
                </div>
                <div class="rounded-md border p-3">
                    <p class="text-xs text-muted-foreground">Provider cost (charged by Pixelforge)</p>
                    <p class="text-lg font-semibold">${{ totals.provider_cost }}</p>
                </div>
                <div class="rounded-md border p-3">
                    <p class="text-xs text-muted-foreground">Profit</p>
                    <p class="text-lg font-semibold" :title="'$' + totals.profit_exact">${{ totals.profit }}</p>
                </div>
                <div class="rounded-md border p-3">
                    <p class="text-xs text-muted-foreground">Generations</p>
                    <p class="text-lg font-semibold">{{ totals.succeeded }} <span class="text-xs font-normal text-muted-foreground">+ {{ totals.failed }} failed</span></p>
                </div>
            </section>

            <section class="space-y-2">
                <h2 class="font-medium">By day</h2>
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead class="text-xs text-muted-foreground">
                            <tr>
                                <th class="py-2 pr-4">Day (UTC)</th>
                                <th class="pr-4">Generations</th>
                                <th class="pr-4">Failed</th>
                                <th class="pr-4">Credit spend</th>
                                <th class="pr-4">Provider cost</th>
                                <th>Profit</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="row in days" :key="row.day" class="border-t">
                                <td class="py-2 pr-4">{{ row.day }}</td>
                                <td class="pr-4">{{ row.succeeded }}</td>
                                <td class="pr-4">{{ row.failed }}</td>
                                <td class="pr-4" :title="'$' + row.credit_spend_exact">${{ row.credit_spend }}</td>
                                <td class="pr-4">${{ row.provider_cost }}</td>
                                <td :title="'$' + row.profit_exact">${{ row.profit }}</td>
                            </tr>
                            <tr v-if="days.length === 0">
                                <td colspan="6" class="py-3 text-muted-foreground">No completed generations in this range.</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>

            <section class="space-y-2">
                <h2 class="font-medium">By user</h2>
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead class="text-xs text-muted-foreground">
                            <tr>
                                <th class="py-2 pr-4">User</th>
                                <th class="pr-4">Generations</th>
                                <th class="pr-4">Failed</th>
                                <th class="pr-4">Credit spend</th>
                                <th class="pr-4">Provider cost</th>
                                <th>Profit</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="row in users" :key="row.user_id" class="border-t">
                                <td class="py-2 pr-4">{{ row.name }}<span class="block text-xs text-muted-foreground">{{ row.email }}</span></td>
                                <td class="pr-4">{{ row.succeeded }}</td>
                                <td class="pr-4">{{ row.failed }}</td>
                                <td class="pr-4" :title="'$' + row.credit_spend_exact">${{ row.credit_spend }}</td>
                                <td class="pr-4">${{ row.provider_cost }}</td>
                                <td :title="'$' + row.profit_exact">${{ row.profit }}</td>
                            </tr>
                            <tr v-if="users.length === 0">
                                <td colspan="6" class="py-3 text-muted-foreground">No completed generations in this range.</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>
        </div>
    </div>
</template>
