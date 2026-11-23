// How a day's spend reads in one short label. Tokens with no known price are never shown as free.
const shortTokens = (n: number) =>
    n >= 1_000_000
        ? `${+(n / 1_000_000).toFixed(1)}M`
        : n >= 1000
          ? `${+(n / 1000).toFixed(n >= 10_000 ? 0 : 1)}k`
          : String(n);

export function costLabel(cost: number, unpricedTokens: number): string {
    const dollars =
        cost === 0 ? '$0' : cost < 0.01 ? '<$0.01' : `$${cost.toFixed(2)}`;

    return unpricedTokens > 0
        ? `${cost > 0 ? `${dollars} + ` : ''}${shortTokens(unpricedTokens)} tokens today`
        : `${dollars} today`;
}

export function costTitle(tokens: number, unpricedTokens: number): string {
    return unpricedTokens > 0
        ? `${shortTokens(tokens)} tokens today. ${shortTokens(unpricedTokens)} of them are from a hosted model with no price in config/factory.php (prices), so they are shown as tokens.`
        : `${shortTokens(tokens)} tokens today. Local models cost nothing.`;
}
