import { Head, Link, router, useForm } from '@inertiajs/react';
import { useRef, useState } from 'react';
import { ArchivePlayer } from '@/components/deer/archive-player';
import { ArchiveRangePicker } from '@/components/deer/archive-range-picker';
import {
    kindNames,
    SightingAccordion,
} from '@/components/deer/sighting-accordion';
import type {
    Sighting,
    SightingKind,
} from '@/components/deer/sighting-accordion';
import InputError from '@/components/input-error';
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
import { localInput } from '@/lib/archive-review';
import type { RecordedInterval, ReviewRange } from '@/lib/archive-review';
import { cameraTest, index, live, store } from '@/routes/deer';

type Playback = {
    range: ReviewRange;
    startAt?: number;
    autoplay?: boolean;
    id: number;
};
type Props = {
    camera: { id: number; name: string } | null;
    canTestCamera: boolean;
    archive: RecordedInterval[] | null;
    kind: SightingKind | null;
    models: Record<string, string>;
    sightings: {
        data: Sighting[];
        next_page_url: string | null;
        prev_page_url: string | null;
    } | null;
    clipUsedBytes: number;
    clipBudgetBytes: number;
};

const ALL_KINDS = 'all';

export default function DeerIndex({
    camera,
    canTestCamera,
    archive: recordings,
    kind,
    models,
    sightings,
    clipUsedBytes,
    clipBudgetBytes,
}: Props) {
    const [showLive, setShowLive] = useState(false);
    const [playbackSpeed, setPlaybackSpeed] = useState(4);
    const [playing, setPlaying] = useState<Playback>();
    const playbackPanel = useRef<HTMLElement>(null);
    const playbackPosition = useRef<number | null>(null);
    const playbackRunning = useRef(true);
    const available = recordings?.length
        ? {
              start: Math.min(
                  ...recordings.map(({ start }) => Date.parse(start)),
              ),
              end: Math.max(...recordings.map(({ end }) => Date.parse(end))),
          }
        : undefined;
    const form = useForm({
        camera_id: camera?.id,
        started_at: '',
        ended_at: '',
    });

    function playRange(range: ReviewRange) {
        playbackPosition.current = null;
        playbackRunning.current = true;
        setPlaying((previous) => ({
            range,
            id: (previous?.id ?? 0) + 1,
        }));
    }

    function isInArchive(sighting: Sighting) {
        const start = Date.parse(sighting.started_at);

        return !!available && start >= available.start && start < available.end;
    }

    function openArchive(sighting: Sighting) {
        if (available) {
            playRange({
                start: Date.parse(sighting.started_at),
                end: available.end,
            });
            playbackPanel.current?.scrollIntoView({ block: 'start' });
        }
    }

    function changeSpeed(speed: number) {
        if (playing && speed > 16 !== playbackSpeed > 16) {
            const { start, end } = playing.range;
            const startAt = Math.min(
                playbackPosition.current ?? start,
                Math.max(start, end - 1000),
            );
            setPlaying({
                ...playing,
                startAt,
                autoplay: playbackRunning.current,
            });
            playbackPosition.current = null;
        }
        setPlaybackSpeed(speed);
    }

    function filterByKind(value: string) {
        router.get(index.url(), value === ALL_KINDS ? {} : { kind: value }, {
            only: ['kind', 'sightings'],
            preserveState: true,
            preserveScroll: true,
            replace: true,
        });
    }

    function markPlayback(field: 'started_at' | 'ended_at') {
        if (playbackPosition.current !== null) {
            form.setData(field, localInput(new Date(playbackPosition.current)));
        }
    }

    return (
        <div className="mx-auto flex w-full max-w-5xl flex-col gap-8 p-5 md:p-8">
            <Head title="Deer" />
            <header className="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h1 className="text-3xl font-semibold tracking-tight">
                        Deer
                    </h1>
                    <p className="text-muted-foreground">
                        {camera?.name ?? 'No camera configured'}
                    </p>
                </div>
                <div className="flex flex-wrap items-center gap-3">
                    <p className="text-sm text-muted-foreground">
                        {(clipUsedBytes / 1024 ** 3).toFixed(2)} of{' '}
                        {clipBudgetBytes / 1024 ** 3} GiB used for saved clips
                    </p>
                    {canTestCamera && (
                        <Button asChild variant="outline">
                            <Link href={cameraTest()}>Test camera</Link>
                        </Button>
                    )}
                </div>
            </header>

            {camera && (
                <section className="flex flex-col gap-4 rounded-lg border p-4">
                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <h2 className="text-lg font-semibold">Live camera</h2>
                        <Button
                            type="button"
                            variant="outline"
                            aria-expanded={showLive}
                            onClick={() => setShowLive(!showLive)}
                        >
                            {showLive ? 'Close live view' : 'View live'}
                        </Button>
                    </div>
                    {showLive && (
                        <iframe
                            src={live.url(
                                { camera: camera.id, asset: 'player' },
                                { query: { autoplay: true, muted: true } },
                            )}
                            title={`${camera.name} live feed`}
                            allow="autoplay; fullscreen"
                            className="aspect-video w-full rounded-md bg-black"
                        />
                    )}
                </section>
            )}

            <section className="flex flex-col gap-4">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <h2 className="text-lg font-semibold">Sightings</h2>
                    <Select
                        value={kind ?? ALL_KINDS}
                        onValueChange={filterByKind}
                    >
                        <SelectTrigger className="w-44" aria-label="Show">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value={ALL_KINDS}>
                                All sightings
                            </SelectItem>
                            {Object.entries(kindNames).map(([value, name]) => (
                                <SelectItem key={value} value={value}>
                                    {name}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                </div>
                {sightings?.data.length ? (
                    <SightingAccordion
                        sightings={sightings.data}
                        models={models}
                        canOpenArchive={isInArchive}
                        onOpenArchive={openArchive}
                    />
                ) : (
                    <p className="text-sm text-muted-foreground">
                        {kind
                            ? 'No sightings of this kind yet.'
                            : 'No sightings yet.'}
                    </p>
                )}
                {(sightings?.prev_page_url || sightings?.next_page_url) && (
                    <nav aria-label="Sighting pages" className="flex gap-2">
                        {sightings.prev_page_url && (
                            <Button asChild variant="outline">
                                <Link href={sightings.prev_page_url}>
                                    Newer
                                </Link>
                            </Button>
                        )}
                        {sightings.next_page_url && (
                            <Button asChild variant="outline">
                                <Link href={sightings.next_page_url}>
                                    Older
                                </Link>
                            </Button>
                        )}
                    </nav>
                )}
            </section>

            {camera && (
                <section
                    ref={playbackPanel}
                    className="flex scroll-mt-4 flex-col gap-4 rounded-lg border p-4"
                >
                    <h2 className="text-lg font-semibold">Camera archive</h2>
                    {available ? (
                        <>
                            <ArchiveRangePicker
                                key={playing?.id}
                                available={available}
                                selected={playing?.range}
                                onPlay={playRange}
                            />
                            <div className="flex items-center gap-3">
                                <Label htmlFor="playback-speed">
                                    Playback speed
                                </Label>
                                <Select
                                    value={String(playbackSpeed)}
                                    onValueChange={(speed) =>
                                        changeSpeed(Number(speed))
                                    }
                                >
                                    <SelectTrigger id="playback-speed">
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {[1, 1.5, 2, 4, 8, 16, 32, 64].map(
                                            (speed) => (
                                                <SelectItem
                                                    key={speed}
                                                    value={String(speed)}
                                                >
                                                    {(speed === 8 ||
                                                        speed === 16) &&
                                                        'Up to '}
                                                    {speed}×
                                                    {speed > 16 ? ' scan' : ''}
                                                </SelectItem>
                                            ),
                                        )}
                                    </SelectContent>
                                </Select>
                            </div>
                            {playbackSpeed > 16 && (
                                <p className="text-sm text-muted-foreground">
                                    Scan shows a frame about every 2–3 seconds.
                                    Use 16× or slower to check brief movement.
                                </p>
                            )}
                        </>
                    ) : (
                        <p className="text-sm text-muted-foreground">
                            {recordings === null
                                ? 'Camera archive unavailable.'
                                : 'No footage is available yet.'}
                        </p>
                    )}
                    {playing && recordings && (
                        <ArchivePlayer
                            key={`${playing.id}:${playbackSpeed > 16}`}
                            camera={camera.id}
                            recordings={recordings}
                            range={playing.range}
                            speed={playbackSpeed}
                            position={playbackPosition}
                            running={playbackRunning}
                            startAt={playing.startAt}
                            autoplay={playing.autoplay}
                        />
                    )}
                </section>
            )}

            {camera && (
                <section className="flex flex-col gap-4 rounded-lg border p-4">
                    <h2 className="text-lg font-semibold">
                        Save a missed deer
                    </h2>
                    <form
                        className="flex flex-wrap items-start gap-4"
                        onSubmit={(event) => {
                            event.preventDefault();
                            form.transform((data) => ({
                                ...data,
                                started_at: new Date(
                                    data.started_at,
                                ).toISOString(),
                                ended_at: new Date(data.ended_at).toISOString(),
                            }));
                            form.post(store.url(), {
                                preserveScroll: true,
                                onSuccess: () => form.reset(),
                            });
                        }}
                    >
                        {(['started_at', 'ended_at'] as const).map((field) => (
                            <div
                                className="flex flex-col items-start gap-2"
                                key={field}
                            >
                                <Label htmlFor={field}>
                                    {field === 'started_at'
                                        ? 'Start time'
                                        : 'End time'}
                                </Label>
                                <Input
                                    id={field}
                                    type="datetime-local"
                                    step="1"
                                    required
                                    value={form.data[field]}
                                    onChange={(event) =>
                                        form.setData(field, event.target.value)
                                    }
                                />
                                <InputError message={form.errors[field]} />
                                {playing && (
                                    <Button
                                        type="button"
                                        variant="link"
                                        className="h-auto p-0"
                                        onClick={() => markPlayback(field)}
                                    >
                                        Use current playback time
                                    </Button>
                                )}
                            </div>
                        ))}
                        <Button
                            type="submit"
                            className="self-end"
                            disabled={form.processing}
                        >
                            Save sighting
                        </Button>
                    </form>
                </section>
            )}
        </div>
    );
}
