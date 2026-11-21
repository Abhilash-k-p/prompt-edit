<script setup lang="ts">
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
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

function submit() {
    form
        .transform((data) => ({ ...data, reference_images: filledReferences.value }))
        .post('/generations', {
            preserveScroll: true,
            onSuccess: () => {
                form.reset('prompt');
                form.reference_images = [''];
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
            v-if="flashStatus"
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
                    <Button type="submit" :disabled="form.processing || !canAfford || form.prompt.trim() === ''">
                        {{ form.processing ? 'Queuing…' : 'Generate' }}
                    </Button>
                    <span v-if="!canAfford" class="text-xs text-destructive">
                        Not enough credits — <Link href="/balances" class="underline">buy more</Link>.
                    </span>
                </div>
            </div>
        </form>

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
