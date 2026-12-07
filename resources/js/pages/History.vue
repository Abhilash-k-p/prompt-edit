<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { formatCost, formatUsd } from '@/lib/money';

type Generation = {
    id: string;
    status: 'queued' | 'processing' | 'succeeded' | 'failed';
    prompt: string;
    size: string;
    quality: string;
    estimated_cost_min: string;
    estimated_cost_max: string;
    user_charge: string | null;
    provider_cost: string | null;
    image_url: string | null;
    image_expired: boolean;
    error: { code?: string; message?: string } | null;
    created_at: string;
};

const props = defineProps<{
    generations: { data: Generation[] };
    balance: string;
    search: string;
}>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'History', href: '/history' }] },
});

const searchTerm = ref(props.search);

const hasPending = computed(() =>
    props.generations.data.some((g) => g.status === 'queued' || g.status === 'processing'),
);

// Live status: poll only while something is still in flight, and only refresh the list prop.
let timer: ReturnType<typeof setInterval> | undefined;
onMounted(() => {
    timer = setInterval(() => {
        if (hasPending.value) {
            router.reload({ only: ['generations'] });
        }
    }, 3000);
});
onBeforeUnmount(() => clearInterval(timer));

// Manually re-check a generation stuck pending (e.g. its webhook was missed): polls Pixelforge now.
const refreshing = ref<string | null>(null);
function recheck(id: string) {
    refreshing.value = id;
    router.post(
        `/generations/${id}/refresh`,
        {},
        {
            preserveScroll: true,
            preserveState: true,
            only: ['generations', 'balance'],
            onFinish: () => {
                refreshing.value = null;
            },
        },
    );
}

function runSearch() {
    router.get('/history', { search: searchTerm.value }, { preserveState: true, preserveScroll: true });
}

function clearSearch() {
    searchTerm.value = '';
    runSearch();
}

const badgeVariant = (status: string) =>
    status === 'succeeded' ? 'default' : status === 'failed' ? 'destructive' : 'secondary';
</script>

<template>
    <Head title="History" />

    <div class="mx-auto w-full max-w-5xl flex-1 space-y-5 p-4">
        <div class="flex items-center justify-between">
            <div>
                <h1 class="text-2xl font-semibold">History</h1>
                <p class="text-muted-foreground text-sm">Your generations, with live status and cost.</p>
            </div>
            <div class="text-right">
                <span class="text-muted-foreground block text-xs">Balance</span>
                <span class="text-lg font-semibold">{{ formatUsd(balance) }}</span>
            </div>
        </div>

        <form class="flex gap-2" @submit.prevent="runSearch">
            <Input v-model="searchTerm" placeholder="Search prompts…" />
            <Button type="submit" variant="outline">Search</Button>
            <Button v-if="search" type="button" variant="ghost" @click="clearSearch">Clear</Button>
        </form>

        <div v-if="generations.data.length === 0" class="text-muted-foreground rounded-xl border p-10 text-center">
            <p v-if="search">No generations match “{{ search }}”.</p>
            <p v-else>No generations yet. <Link href="/generate" class="underline">Create one</Link>.</p>
        </div>

        <ul class="grid gap-4">
            <li
                v-for="g in generations.data"
                :key="g.id"
                class="flex flex-col gap-4 rounded-xl border p-4 sm:flex-row"
            >
                <div class="bg-muted flex size-28 shrink-0 items-center justify-center overflow-hidden rounded-lg">
                    <img
                        v-if="g.status === 'succeeded' && g.image_url && !g.image_expired"
                        :src="g.image_url"
                        :alt="g.prompt"
                        class="size-full object-cover"
                    />
                    <span v-else-if="g.status === 'succeeded' && g.image_expired" class="text-muted-foreground px-2 text-center text-xs">
                        Image URL expired
                    </span>
                    <span v-else-if="g.status === 'failed'" class="text-destructive text-xs">Failed</span>
                    <span v-else class="text-muted-foreground animate-pulse text-xs capitalize">{{ g.status }}…</span>
                </div>

                <div class="min-w-0 flex-1 space-y-2">
                    <div class="flex items-start justify-between gap-3">
                        <p class="min-w-0 flex-1 font-medium">{{ g.prompt }}</p>
                        <Badge :variant="badgeVariant(g.status)" class="capitalize">{{ g.status }}</Badge>
                    </div>
                    <div class="text-muted-foreground flex flex-wrap gap-x-4 gap-y-1 text-xs">
                        <span>{{ g.size }} · {{ g.quality }}</span>
                        <span>{{ new Date(g.created_at).toLocaleString() }}</span>
                    </div>
                    <div class="flex flex-wrap gap-x-6 gap-y-1 text-sm">
                        <span>
                            <span class="text-muted-foreground">Estimated:</span>
                            {{ formatCost(g.estimated_cost_min) }} – {{ formatCost(g.estimated_cost_max) }}
                        </span>
                        <span v-if="g.status === 'succeeded'">
                            <span class="text-muted-foreground">Charged:</span>
                            <span class="font-semibold">{{ formatCost(g.user_charge) }}</span>
                        </span>
                        <span v-else-if="g.status === 'failed'" class="text-muted-foreground">Charged: free</span>
                    </div>
                    <p v-if="g.error?.message" class="text-destructive text-xs">{{ g.error.message }}</p>

                    <div v-if="g.status === 'queued' || g.status === 'processing'" class="pt-1">
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            :disabled="refreshing === g.id"
                            @click="recheck(g.id)"
                        >
                            {{ refreshing === g.id ? 'Checking…' : 'Re-check status' }}
                        </Button>
                        <span class="text-muted-foreground ml-2 text-xs">Stuck? Fetch the latest status from Pixelforge.</span>
                    </div>
                </div>
            </li>
        </ul>
    </div>
</template>
