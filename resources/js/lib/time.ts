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

/** The date and time of a moment, in the viewer's zone: "Nov 27, 3:42 PM", with the year when it is not this year. */
export function stamp(iso: string | null): string {
    if (!iso) return '';
    const date = new Date(iso);

    return date.toLocaleString(undefined, {
        month: 'short',
        day: 'numeric',
        ...(date.getFullYear() === new Date().getFullYear()
            ? {}
            : { year: 'numeric' }),
        hour: 'numeric',
        minute: '2-digit',
    });
}
