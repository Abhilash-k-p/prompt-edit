<script setup lang="ts">
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, nextTick, onUnmounted, ref } from 'vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import InputError from '@/components/InputError.vue';
import { estimateRange, type PricingTables } from '@/lib/estimate';
import { formatCost, formatUsd } from '@/lib/money';

const props = defineProps<{
    pricing: PricingTables;
    markup: string;
    sizes: string[];
    qualities: string[];
    maxReferenceImages: number;
    maxPromptLength: number;
    balance: string;
    recent: { data: GenerationRow[] };
}>();

type GenerationRow = {
    id: string;
    status: string;
    prompt: string;
    estimated_cost_max: string;
    user_charge: string | null;
};

type GenerationStatus = {
    id: string;
    status: string;
    prompt: string;
    image_url: string | null;
    image_expired: boolean;
    error: { code?: string; message?: string } | null;
    user_charge: string | null;
    estimated_cost_max: string;
};

defineOptions({
    layout: { breadcrumbs: [{ title: 'Generate', href: '/generate' }] },
});

const page = usePage();
const flashStatus = computed(() => (page.props.flash as { status?: string } | undefined)?.status);

const form = useForm({
    prompt: '',
    size: props.sizes[0] ?? '1024x1024',
    quality: props.qualities[1] ?? 'medium',
    reference_images: [''] as string[],
});

const filledReferences = computed(() =>
    form.reference_images.map((u) => u.trim()).filter((u) => u !== ''),
);

const estimate = computed(() =>
    estimateRange(
        props.pricing,
        Number(props.markup),
        form.prompt,
        form.size,
        form.quality,
        filledReferences.value.length,
    ),
);

const canAfford = computed(() => estimate.value.max <= Number(props.balance));

function addReference() {
    if (form.reference_images.length < props.maxReferenceImages) {
        form.reference_images.push('');
    }
}

function removeReference(index: number) {
    form.reference_images.splice(index, 1);
    if (form.reference_images.length === 0) {
        form.reference_images.push('');
    }
}

// The generation currently being watched: drives the loader / image / error card.
const active = ref<GenerationStatus | null>(null);
const resultCard = ref<HTMLElement | null>(null);
let pollTimer: ReturnType<typeof setInterval> | undefined;

const isTerminal = (status: string) => status === 'succeeded' || status === 'failed';

const inFlight = computed(() => active.value !== null && !isTerminal(active.value.status));

function stopPolling() {
    if (pollTimer) {
        clearInterval(pollTimer);
        pollTimer = undefined;
    }
}

async function poll(id: string) {
    try {
        const res = await fetch(`/generations/${id}/status`, {
            headers: { Accept: 'application/json' },
        });
        if (!res.ok) return; // transient — keep polling
        const body = await res.json();
        const data: GenerationStatus = body.data ?? body;
        active.value = data;
        if (isTerminal(data.status)) {
            stopPolling();
            // Reflect the new charge/balance and history row once it settles.
            router.reload({ only: ['recent', 'balance'] });
        }
    } catch {
        // network blip — the next tick retries
    }
}

function startPolling(id: string) {
    stopPolling();
    poll(id); // fire immediately, then on an interval
    pollTimer = setInterval(() => poll(id), 2000);
}

function dismissResult() {
    stopPolling();
    active.value = null;
}

onUnmounted(stopPolling);

function submit() {
    const submittedPrompt = form.prompt.trim();
    const estimatedMax = String(estimate.value.max);

    form
        .transform((data) => ({ ...data, reference_images: filledReferences.value }))
        .post('/generations', {
            preserveScroll: true,
            onSuccess: () => {
                const id = (page.props.flash as { generationId?: string } | undefined)?.generationId;
                form.reset('prompt');
                form.reference_images = [''];

                if (id) {
                    active.value = {
                        id,
                        status: 'queued',
                        prompt: submittedPrompt,
                        image_url: null,
                        image_expired: false,
                        error: null,
                        user_charge: null,
                        estimated_cost_max: estimatedMax,
                    };
                    startPolling(id);

                    // Move the user to where the image will appear.
                    nextTick(() => {
                        resultCard.value?.scrollIntoView({ behavior: 'smooth', block: 'start' });
                        resultCard.value?.focus();
                    });
                }
            },
        });
}
</script>

<template>
    <Head title="Generate" />

    <div class="mx-auto w-full max-w-3xl flex-1 space-y-6 p-4">
        <div class="flex items-center justify-between">
            <div>
                <h1 class="text-2xl font-semibold">Generate an image</h1>
                <p class="text-muted-foreground text-sm">Describe what you want and we'll create it with Pixelforge.</p>
            </div>
            <Link href="/balances" class="text-right">
                <span class="text-muted-foreground block text-xs">Balance</span>
                <span class="text-lg font-semibold">{{ formatUsd(balance) }}</span>
            </Link>
        </div>

        <div
            v-if="flashStatus && !active"
            class="rounded-lg border border-green-500/30 bg-green-500/10 px-4 py-3 text-sm text-green-700 dark:text-green-400"
        >
            {{ flashStatus }}
        </div>

        <form class="space-y-5 rounded-xl border p-5" @submit.prevent="submit">
            <div class="grid gap-2">
                <Label for="prompt">Prompt</Label>
                <textarea
                    id="prompt"
                    v-model="form.prompt"
                    :maxlength="maxPromptLength"
                    rows="4"
                    placeholder="A lighthouse on a cliff at dawn, oil painting"
                    class="border-input bg-background focus-visible:ring-ring min-h-[96px] w-full rounded-md border px-3 py-2 text-sm shadow-sm focus-visible:ring-1 focus-visible:outline-none"
                />
                <div class="text-muted-foreground flex justify-between text-xs">
                    <span>Tip: try keywords like <code>[slow]</code>, <code>[fail]</code> or <code>[duplicate]</code> to exercise edge cases.</span>
                    <span>{{ form.prompt.length }}/{{ maxPromptLength }}</span>
                </div>
                <InputError :message="form.errors.prompt" />
            </div>

            <div class="grid gap-4 sm:grid-cols-2">
                <div class="grid gap-2">
                    <Label>Size</Label>
                    <Select v-model="form.size">
                        <SelectTrigger><SelectValue /></SelectTrigger>
                        <SelectContent>
                            <SelectItem v-for="s in sizes" :key="s" :value="s">{{ s }}</SelectItem>
                        </SelectContent>
                    </Select>
                </div>
                <div class="grid gap-2">
                    <Label>Quality</Label>
                    <Select v-model="form.quality">
                        <SelectTrigger><SelectValue /></SelectTrigger>
                        <SelectContent>
                            <SelectItem v-for="q in qualities" :key="q" :value="q" class="capitalize">{{ q }}</SelectItem>
                        </SelectContent>
                    </Select>
                </div>
            </div>

            <div class="grid gap-2">
                <Label>Reference image URLs <span class="text-muted-foreground">(optional, up to {{ maxReferenceImages }})</span></Label>
                <div v-for="(_, index) in form.reference_images" :key="index" class="flex gap-2">
                    <Input v-model="form.reference_images[index]" type="url" placeholder="https://example.com/style.png" />
                    <Button type="button" variant="ghost" size="icon" @click="removeReference(index)">✕</Button>
                </div>
                <div>
                    <Button
                        v-if="form.reference_images.length < maxReferenceImages"
                        type="button"
                        variant="outline"
                        size="sm"
                        @click="addReference"
                    >
                        + Add reference
                    </Button>
                </div>
                <InputError :message="form.errors.reference_images" />
            </div>

            <div class="flex flex-col gap-3 rounded-lg border bg-muted/40 p-4 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <div class="text-muted-foreground text-xs">Estimated cost</div>
                    <div class="text-lg font-semibold">
                        {{ formatCost(estimate.min) }} – {{ formatCost(estimate.max) }}
                    </div>
                    <div class="text-muted-foreground text-xs">
                        Final price is set from actual usage once it finishes. Failed generations are free.
                    </div>
                </div>
                <div class="flex flex-col items-stretch gap-1 sm:items-end">
                    <Button type="submit" :disabled="form.processing || inFlight || !canAfford || form.prompt.trim() === ''">
                        <svg v-if="form.processing || inFlight" class="mr-2 h-4 w-4 animate-spin" viewBox="0 0 24 24" fill="none">
                            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" />
                            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 0 1 8-8v4a4 4 0 0 0-4 4H4z" />
                        </svg>
                        {{ form.processing ? 'Queuing…' : inFlight ? 'Generating…' : 'Generate' }}
                    </Button>
                    <span v-if="!canAfford" class="text-xs text-destructive">
                        Not enough credits — <Link href="/balances" class="underline">buy more</Link>.
                    </span>
                </div>
            </div>
        </form>

        <!-- Live result: loader while generating, then the image or an error. -->
        <div
            v-if="active"
            ref="resultCard"
            tabindex="-1"
            class="scroll-mt-4 rounded-xl border p-5 outline-none focus-visible:ring-2 focus-visible:ring-primary/50"
        >
            <div class="mb-3 flex items-start justify-between gap-4">
                <div>
                    <h2 class="font-medium">Result</h2>
                    <p class="text-muted-foreground line-clamp-2 text-sm">{{ active.prompt }}</p>
                </div>
                <Button type="button" variant="ghost" size="sm" @click="dismissResult">Dismiss</Button>
            </div>

            <!-- In flight -->
            <div
                v-if="!isTerminal(active.status)"
                class="flex flex-col items-center justify-center gap-3 rounded-lg border border-dashed py-12 text-center"
            >
                <svg class="text-primary h-8 w-8 animate-spin" viewBox="0 0 24 24" fill="none">
                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" />
                    <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 0 1 8-8v4a4 4 0 0 0-4 4H4z" />
                </svg>
                <div class="text-sm font-medium">
                    {{ active.status === 'processing' ? 'Generating your image…' : 'Queued…' }}
                </div>
                <p class="text-muted-foreground max-w-sm text-xs">
                    This can take a few seconds. You can keep this tab open — it updates automatically.
                </p>
            </div>

            <!-- Succeeded -->
            <div v-else-if="active.status === 'succeeded'" class="space-y-3">
                <img
                    v-if="active.image_url && !active.image_expired"
                    :src="active.image_url"
                    :alt="active.prompt"
                    class="w-full rounded-lg border"
                />
                <div
                    v-else
                    class="text-muted-foreground rounded-lg border border-dashed py-12 text-center text-sm"
                >
                    Image is no longer available.
                </div>
                <div class="flex items-center justify-between text-sm">
                    <span class="font-medium text-green-700 dark:text-green-400">Done</span>
                    <span v-if="active.user_charge" class="text-muted-foreground">
                        Charged {{ formatCost(active.user_charge) }}
                    </span>
                </div>
            </div>

            <!-- Failed -->
            <div
                v-else
                class="text-destructive rounded-lg border border-destructive/30 bg-destructive/10 px-4 py-3 text-sm"
            >
                <div class="font-medium">Generation failed</div>
                <p class="mt-1">
                    {{ active.error?.message ?? 'Something went wrong. You were not charged.' }}
                </p>
                <p class="mt-1 text-xs opacity-80">Failed generations are free — your balance was not affected.</p>
            </div>
        </div>

        <div v-if="recent.data.length" class="space-y-2">
            <div class="flex items-center justify-between">
                <h2 class="font-medium">Recent</h2>
                <Link href="/history" class="text-muted-foreground text-sm underline">View all</Link>
            </div>
            <ul class="divide-y rounded-xl border">
                <li v-for="g in recent.data" :key="g.id" class="flex items-center justify-between gap-4 px-4 py-3 text-sm">
                    <span class="truncate">{{ g.prompt }}</span>
                    <span class="flex shrink-0 items-center gap-3">
                        <span class="text-muted-foreground capitalize">{{ g.status }}</span>
                        <span>{{ g.user_charge ? formatCost(g.user_charge) : '~' + formatCost(g.estimated_cost_max) }}</span>
                    </span>
                </li>
            </ul>
        </div>
    </div>
</template>
