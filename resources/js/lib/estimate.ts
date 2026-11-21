// Client-side mirror of the server's Pricing::estimate(), used for instant feedback as the user
// types. The server recomputes this authoritatively on submit — this is a preview only.

export type PricingTables = {
    rates: Record<string, string>;
    tokens: {
        characters_per_text_token: number;
        text_token_variance: number;
        per_reference_image: number;
        output: Record<string, Record<string, number>>;
        reasoning: Record<string, { min: number; max: number }>;
    };
};

function providerCost(
    rates: Record<string, string>,
    text: number,
    image: number,
    output: number,
    reasoning: number,
): number {
    return (
        (text * Number(rates.input_text_tokens) +
            image * Number(rates.input_image_tokens) +
            output * Number(rates.output_tokens) +
            reasoning * Number(rates.reasoning_tokens)) /
        1_000_000
    );
}

export function estimateRange(
    pricing: PricingTables,
    markup: number,
    prompt: string,
    size: string,
    quality: string,
    referenceImageCount: number,
): { min: number; max: number } {
    const t = pricing.tokens;
    const nominalText = Math.ceil(prompt.length / t.characters_per_text_token);
    const textMin = Math.floor(nominalText * (1 - t.text_token_variance));
    const textMax = Math.ceil(nominalText * (1 + t.text_token_variance));

    const image = referenceImageCount * t.per_reference_image;
    const output = t.output[quality]?.[size] ?? 0;
    const reasoning = t.reasoning[quality] ?? { min: 0, max: 0 };

    const factor = 1 + markup;
    const min = providerCost(pricing.rates, textMin, image, output, reasoning.min) * factor;
    const max = providerCost(pricing.rates, textMax, image, output, reasoning.max) * factor;

    return { min, max };
}
