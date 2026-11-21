// Display-only money helpers. The server is always authoritative on recorded amounts; these are
// for formatting strings/numbers in the UI.

export function formatUsd(value: string | number | null | undefined, decimals = 2): string {
    if (value === null || value === undefined || value === '') {
        return '—';
    }
    const n = typeof value === 'string' ? Number(value) : value;
    if (Number.isNaN(n)) {
        return '—';
    }
    return '$' + n.toFixed(decimals);
}

// Costs are often fractions of a cent — show more precision so they don't collapse to $0.00.
export function formatCost(value: string | number | null | undefined): string {
    return formatUsd(value, 4);
}
