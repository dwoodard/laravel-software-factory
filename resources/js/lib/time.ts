/** A short "how long ago": now, 5m, 3h, 2d. */
export function ago(iso: string | null): string {
    if (!iso) return '';
    const minutes = Math.max(
        0,
        Math.round((Date.now() - new Date(iso).getTime()) / 60_000),
    );

    return minutes < 1
        ? 'now'
        : minutes < 60
          ? `${minutes}m`
          : minutes < 1440
            ? `${Math.round(minutes / 60)}h`
            : `${Math.round(minutes / 1440)}d`;
}
