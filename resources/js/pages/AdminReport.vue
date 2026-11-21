<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { reactive } from 'vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { formatCost, formatUsd } from '@/lib/money';

type DailyRow = {
    date: string;
    generations: number;
    spend: string;
    cost: string;
    profit: string;
    pixelforge_cost: string | null;
    matches: boolean | null;
};

type UserRow = {
    date: string;
    user_name: string;
    user_email: string;
    generations: number;
    spend: string;
    cost: string;
    profit: string;
};

const props = defineProps<{
    startDate: string;
    endDate: string;
    rows: UserRow[];
    daily: DailyRow[];
    totals: { spend: string; cost: string; profit: string; generations: number };
}>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'Admin report', href: '/admin/report' }] },
});

const range = reactive({ start_date: props.startDate, end_date: props.endDate });

function apply() {
    router.get('/admin/report', { ...range }, { preserveState: true, preserveScroll: true });
}
</script>

<template>
    <Head title="Admin report" />

    <div class="mx-auto w-full max-w-6xl flex-1 space-y-6 p-4">
        <div>
            <h1 class="text-2xl font-semibold">Operator report</h1>
            <p class="text-muted-foreground text-sm">
                Credit spend, provider cost and profit by UTC day and user. Provider cost reconciles against
                Pixelforge's <code>GET /v1/usage</code>.
            </p>
        </div>

        <form class="flex flex-wrap items-end gap-3" @submit.prevent="apply">
            <div class="grid gap-1">
                <Label for="start">From</Label>
                <Input id="start" v-model="range.start_date" type="date" />
            </div>
            <div class="grid gap-1">
                <Label for="end">To</Label>
                <Input id="end" v-model="range.end_date" type="date" />
            </div>
            <Button type="submit" variant="outline">Apply</Button>
        </form>

        <!-- Totals -->
        <div class="grid gap-4 sm:grid-cols-4">
            <div class="rounded-xl border p-4">
                <div class="text-muted-foreground text-xs">Generations</div>
                <div class="text-2xl font-semibold">{{ totals.generations }}</div>
            </div>
            <div class="rounded-xl border p-4">
                <div class="text-muted-foreground text-xs">Credit spend</div>
                <div class="text-2xl font-semibold">{{ formatUsd(totals.spend, 4) }}</div>
            </div>
            <div class="rounded-xl border p-4">
                <div class="text-muted-foreground text-xs">Provider cost</div>
                <div class="text-2xl font-semibold">{{ formatUsd(totals.cost, 4) }}</div>
            </div>
            <div class="rounded-xl border p-4">
                <div class="text-muted-foreground text-xs">Profit</div>
                <div class="text-2xl font-semibold text-green-600 dark:text-green-400">{{ formatUsd(totals.profit, 4) }}</div>
            </div>
        </div>

        <!-- Daily reconciliation -->
        <div class="space-y-2">
            <h2 class="font-medium">By day — reconciled with Pixelforge</h2>
            <div class="overflow-x-auto rounded-xl border">
                <table class="w-full text-sm">
                    <thead class="bg-muted/50 text-muted-foreground text-left text-xs uppercase">
                        <tr>
                            <th class="px-4 py-2 font-medium">Date (UTC)</th>
                            <th class="px-4 py-2 text-right font-medium">Gens</th>
                            <th class="px-4 py-2 text-right font-medium">Spend</th>
                            <th class="px-4 py-2 text-right font-medium">Our cost</th>
                            <th class="px-4 py-2 text-right font-medium">Pixelforge cost</th>
                            <th class="px-4 py-2 text-right font-medium">Profit</th>
                            <th class="px-4 py-2 text-center font-medium">Match</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        <tr v-for="d in daily" :key="d.date">
                            <td class="px-4 py-2 whitespace-nowrap">{{ d.date }}</td>
                            <td class="px-4 py-2 text-right">{{ d.generations }}</td>
                            <td class="px-4 py-2 text-right font-mono">{{ formatCost(d.spend) }}</td>
                            <td class="px-4 py-2 text-right font-mono">{{ formatCost(d.cost) }}</td>
                            <td class="px-4 py-2 text-right font-mono">{{ d.pixelforge_cost ? formatCost(d.pixelforge_cost) : '—' }}</td>
                            <td class="px-4 py-2 text-right font-mono text-green-600 dark:text-green-400">{{ formatCost(d.profit) }}</td>
                            <td class="px-4 py-2 text-center">
                                <Badge v-if="d.matches === true" variant="default">✓</Badge>
                                <Badge v-else-if="d.matches === false" variant="destructive">✗</Badge>
                                <span v-else class="text-muted-foreground text-xs">n/a</span>
                            </td>
                        </tr>
                        <tr v-if="daily.length === 0">
                            <td colspan="7" class="text-muted-foreground px-4 py-6 text-center">No billed generations in this range.</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Per user per day -->
        <div class="space-y-2">
            <h2 class="font-medium">By day &amp; user</h2>
            <div class="overflow-x-auto rounded-xl border">
                <table class="w-full text-sm">
                    <thead class="bg-muted/50 text-muted-foreground text-left text-xs uppercase">
                        <tr>
                            <th class="px-4 py-2 font-medium">Date (UTC)</th>
                            <th class="px-4 py-2 font-medium">User</th>
                            <th class="px-4 py-2 text-right font-medium">Gens</th>
                            <th class="px-4 py-2 text-right font-medium">Spend</th>
                            <th class="px-4 py-2 text-right font-medium">Cost</th>
                            <th class="px-4 py-2 text-right font-medium">Profit</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        <tr v-for="(r, i) in rows" :key="r.date + r.user_email + i">
                            <td class="px-4 py-2 whitespace-nowrap">{{ r.date }}</td>
                            <td class="px-4 py-2">
                                <div>{{ r.user_name }}</div>
                                <div class="text-muted-foreground text-xs">{{ r.user_email }}</div>
                            </td>
                            <td class="px-4 py-2 text-right">{{ r.generations }}</td>
                            <td class="px-4 py-2 text-right font-mono">{{ formatCost(r.spend) }}</td>
                            <td class="px-4 py-2 text-right font-mono">{{ formatCost(r.cost) }}</td>
                            <td class="px-4 py-2 text-right font-mono text-green-600 dark:text-green-400">{{ formatCost(r.profit) }}</td>
                        </tr>
                        <tr v-if="rows.length === 0">
                            <td colspan="6" class="text-muted-foreground px-4 py-6 text-center">No data.</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</template>
