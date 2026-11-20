export type RecordedInterval = { start: string; end: string };
export type ReviewRange = { start: number; end: number };

export const recordingTime = new Intl.DateTimeFormat(undefined, {
    dateStyle: 'medium',
    timeStyle: 'medium',
});

export function localInput(date: Date): string {
    const local = new Date(date.getTime() - date.getTimezoneOffset() * 60_000);
    return local.toISOString().slice(0, 19);
}

export function lastNight(now: Date): ReviewRange {
    const end = new Date(now);
    end.setHours(8, 0, 0, 0);
    const start = new Date(end);
    start.setDate(start.getDate() - 1);
    start.setHours(18, 0, 0, 0);

    return {
        start: start.getTime(),
        end: Math.min(end.getTime(), now.getTime()),
    };
}

export function recordedSpans(
    recordings: RecordedInterval[],
    range: ReviewRange,
) {
    return recordings
        .map((recording) => ({
            start: Math.max(Date.parse(recording.start), range.start),
            end: Math.min(Date.parse(recording.end), range.end),
            exactStart: recording.start,
        }))
        .filter(({ start, end }) => start < end)
        .sort((first, second) => first.start - second.start);
}

export function segmentAt(
    spans: ReturnType<typeof recordedSpans>,
    time: number,
    seconds = 30,
) {
    const span = spans.find(({ end }) => time < end);
    if (!span) {
        return null;
    }

    const start = Math.max(time, span.start);
    return {
        start,
        end:
            span.end - start <= seconds * 1000 + 250
                ? span.end
                : start + seconds * 1000,
        timestamp:
            start === Date.parse(span.exactStart)
                ? span.exactStart
                : new Date(start).toISOString(),
    };
}
