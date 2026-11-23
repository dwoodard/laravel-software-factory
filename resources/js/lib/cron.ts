const DAYS = [
    'Sunday',
    'Monday',
    'Tuesday',
    'Wednesday',
    'Thursday',
    'Friday',
    'Saturday',
];
const MONTHS = [
    'January',
    'February',
    'March',
    'April',
    'May',
    'June',
    'July',
    'August',
    'September',
    'October',
    'November',
    'December',
];
const MACROS: Record<string, string> = {
    '@yearly': '0 0 1 1 *',
    '@annually': '0 0 1 1 *',
    '@monthly': '0 0 1 * *',
    '@weekly': '0 0 * * 0',
    '@daily': '0 0 * * *',
    '@midnight': '0 0 * * *',
    '@hourly': '0 * * * *',
};

type Field =
    | { kind: 'any' }
    | { kind: 'step'; step: number }
    | { kind: 'range'; from: number; to: number }
    | { kind: 'list'; values: number[] };

/** One field of a cron expression. Null for the forms this does not describe, such as a step inside a range. */
function field(
    text: string,
    min: number,
    max: number,
    names: string[] = [],
): Field | null {
    const number = (part: string): number | null => {
        const named = names.findIndex(
            (name) => name.slice(0, 3).toUpperCase() === part.toUpperCase(),
        );
        const value =
            named >= 0 ? named + min : /^\d+$/.test(part) ? Number(part) : NaN;

        return value >= min && value <= max ? value : null;
    };

    if (text === '*') {
        return { kind: 'any' };
    }

    const step = /^\*\/(\d+)$/.exec(text);
    if (step) {
        return Number(step[1]) > 0
            ? { kind: 'step', step: Number(step[1]) }
            : null;
    }

    const range = /^([^,\-/]+)-([^,\-/]+)$/.exec(text);
    if (range) {
        const [from, to] = [number(range[1]), number(range[2])];

        return from !== null && to !== null && from < to
            ? { kind: 'range', from, to }
            : null;
    }

    const values = text.split(',').map(number);

    return values.every((value) => value !== null)
        ? {
              kind: 'list',
              values: [...new Set(values as number[])].sort((a, b) => a - b),
          }
        : null;
}

const join = (parts: string[]): string =>
    parts.length < 2
        ? parts.join('')
        : `${parts.slice(0, -1).join(', ')} and ${parts[parts.length - 1]}`;
const pad = (value: number): string => String(value).padStart(2, '0');

/** Which days a job runs on, such as "every day", "Monday to Friday" or "on day 1 of the month in January". */
function days(dom: Field, month: Field, dow: Field): string | null {
    // Cron runs a job when either the day of the month or the day of the week matches, which reads badly in one line.
    if (
        (dom.kind !== 'any' && dow.kind !== 'any') ||
        dom.kind === 'step' ||
        month.kind === 'step' ||
        dow.kind === 'step'
    ) {
        return null;
    }

    const named = (value: Field, names: string[], offset: number): string =>
        value.kind === 'range'
            ? `${names[value.from - offset]} to ${names[value.to - offset]}`
            : join(
                  (value.kind === 'list' ? value.values : []).map(
                      (v) => names[v - offset],
                  ),
              );
    const inMonth =
        month.kind === 'any'
            ? ''
            : `${month.kind === 'range' ? ' from' : ' in'} ${named(month, MONTHS, 1)}`;

    if (dow.kind !== 'any') {
        return (
            (dow.kind === 'range'
                ? named(dow, DAYS, 0)
                : `on ${named(dow, DAYS, 0)}`) + inMonth
        );
    }
    if (dom.kind === 'range') {
        return `on days ${dom.from} to ${dom.to} of the month${inMonth}`;
    }
    if (dom.kind === 'list') {
        return `on day${dom.values.length > 1 ? 's' : ''} ${join(dom.values.map(String))} of the month${inMonth}`;
    }

    return inMonth ? `every day${inMonth}` : 'every day';
}

/**
 * A cron expression in plain words, such as "Every day at 02:00 UTC". Schedules run in UTC, so the times say so.
 * Null when the expression is not one this can put into words, and then only the expression itself is shown.
 */
export function describeCron(expression: string): string | null {
    const parts = (MACROS[expression.trim().toLowerCase()] ?? expression)
        .trim()
        .split(/\s+/);
    if (parts.length !== 5) {
        return null;
    }

    const minute = field(parts[0], 0, 59);
    const hour = field(parts[1], 0, 23);
    const dom = field(parts[2], 1, 31);
    const month = field(parts[3], 1, 12, MONTHS);
    // Sunday is 0 or 7.
    const dow = field(parts[4].replace(/\b7\b/g, '0'), 0, 6, DAYS);
    if (!minute || !hour || !dom || !month || !dow) {
        return null;
    }

    const when = days(dom, month, dow);
    if (when === null) {
        return null;
    }
    const sentence = (text: string): string =>
        text.charAt(0).toUpperCase() + text.slice(1);
    const onDays = when === 'every day' ? '' : `, ${when}`;

    // A fixed minute at fixed hours: one or more times of day.
    if (
        minute.kind === 'list' &&
        minute.values.length === 1 &&
        hour.kind === 'list'
    ) {
        return sentence(
            `${when} at ${join(hour.values.map((h) => `${pad(h)}:${pad(minute.values[0])}`))} UTC`,
        );
    }

    const within =
        hour.kind === 'range'
            ? ` from ${pad(hour.from)}:00 to ${pad(hour.to)}:59 UTC`
            : hour.kind === 'list'
              ? ` ${join(hour.values.map((h) => `from ${pad(h)}:00 to ${pad(h)}:59`))} UTC`
              : '';
    if (
        hour.kind !== 'step' &&
        (minute.kind === 'any' || minute.kind === 'step')
    ) {
        const every =
            minute.kind === 'any' || minute.step === 1
                ? 'Every minute'
                : `Every ${minute.step} minutes`;

        return every + within + onDays;
    }

    if (
        minute.kind === 'list' &&
        minute.values.length === 1 &&
        hour.kind !== 'list'
    ) {
        const past =
            minute.values[0] === 0
                ? ''
                : ` at ${minute.values[0]} minute${minute.values[0] === 1 ? '' : 's'} past the hour`;
        const every =
            hour.kind === 'step' && hour.step > 1
                ? `Every ${hour.step} hours`
                : 'Every hour';

        return every + past + within + onDays;
    }

    return null;
}
