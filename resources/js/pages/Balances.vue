<script setup lang="ts">
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { formatUsd } from '@/lib/money';

type Transaction = {
    id: number;
    type: 'grant' | 'purchase' | 'hold' | 'release' | 'settle';
    amount: string;
    balance_after: string;
    description: string | null;
    created_at: string;
};

const props = defineProps<{
    balance: string;
    packs: string[];
    transactions: Transaction[];
}>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'Balances', href: '/balances' }] },
});

const page = usePage();
const flashStatus = computed(() => (page.props.flash as { status?: string } | undefined)?.status);

const form = useForm({ amount: '' });

function buy(amount: string) {
    router.post('/balances/purchase', { amount }, { preserveScroll: true });
}

function buyCustom() {
    form.post('/balances/purchase', { preserveScroll: true, onSuccess: () => form.reset() });
}

const typeLabel: Record<string, string> = {
    grant: 'Welcome credit',
    purchase: 'Purchase',
    hold: 'Hold',
    release: 'Hold released',
    settle: 'Generation charge',
};
</script>

<template>
    <Head title="Balances" />

    <div class="mx-auto w-full max-w-3xl flex-1 space-y-6 p-4">
        <div>
            <h1 class="text-2xl font-semibold">Credits</h1>
            <p class="text-muted-foreground text-sm">Credits are US dollars. Buying is simulated — no real payment is taken.</p>
        </div>

        <div
            v-if="flashStatus"
            class="rounded-lg border border-green-500/30 bg-green-500/10 px-4 py-3 text-sm text-green-700 dark:text-green-400"
        >
            {{ flashStatus }}
        </div>

        <div class="rounded-xl border p-6">
            <div class="text-muted-foreground text-sm">Current balance</div>
            <div class="text-4xl font-bold">{{ formatUsd(balance) }}</div>

            <div class="mt-5 space-y-3">
                <Label>Buy credits</Label>
                <div class="flex flex-wrap gap-2">
                    <Button v-for="pack in packs" :key="pack" variant="outline" @click="buy(pack)">
                        + {{ formatUsd(pack) }}
                    </Button>
                </div>
                <form class="flex max-w-xs gap-2 pt-2" @submit.prevent="buyCustom">
                    <Input v-model="form.amount" type="number" min="1" max="1000" step="0.01" placeholder="Custom amount" />
                    <Button type="submit" :disabled="form.processing">Buy</Button>
                </form>
            </div>
        </div>

        <div class="space-y-2">
            <h2 class="font-medium">Transactions</h2>
            <div class="overflow-x-auto rounded-xl border">
                <table class="w-full text-sm">
                    <thead class="bg-muted/50 text-muted-foreground text-left text-xs uppercase">
                        <tr>
                            <th class="px-4 py-2 font-medium">When</th>
                            <th class="px-4 py-2 font-medium">Type</th>
                            <th class="px-4 py-2 text-right font-medium">Amount</th>
                            <th class="px-4 py-2 text-right font-medium">Balance</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        <tr v-for="t in transactions" :key="t.id">
                            <td class="text-muted-foreground px-4 py-2 whitespace-nowrap">{{ new Date(t.created_at).toLocaleString() }}</td>
                            <td class="px-4 py-2">{{ typeLabel[t.type] ?? t.type }}</td>
                            <td
                                class="px-4 py-2 text-right font-mono"
                                :class="Number(t.amount) >= 0 ? 'text-green-600 dark:text-green-400' : 'text-destructive'"
                            >
                                {{ Number(t.amount) >= 0 ? '+' : '' }}{{ formatUsd(t.amount, 4) }}
                            </td>
                            <td class="px-4 py-2 text-right font-mono">{{ formatUsd(t.balance_after, 4) }}</td>
                        </tr>
                        <tr v-if="transactions.length === 0">
                            <td colspan="4" class="text-muted-foreground px-4 py-6 text-center">No transactions yet.</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</template>
