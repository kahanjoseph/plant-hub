import { Head, Link, router, useForm } from '@inertiajs/react';
import { useRef, useState } from 'react';
import { ArchivePlayer } from '@/components/deer/archive-player';
import { ArchiveRangePicker } from '@/components/deer/archive-range-picker';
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
import { localInput, recordingTime as dateFormat } from '@/lib/archive-review';
import type { RecordedInterval, ReviewRange } from '@/lib/archive-review';
import {
    cameraTest,
    clip,
    deleteClip,
    live,
    review,
    store,
} from '@/routes/deer';

type Playback = (
    | {
          kind: 'range';
          range: ReviewRange;
          startAt?: number;
          autoplay?: boolean;
      }
    | { kind: 'clip'; url: string }
) & { id: number };
type Sighting = {
    id: number;
    started_at: string;
    ended_at: string | null;
    confidence: number | null;
    trigger_rule: 'two_at_75' | 'one_at_85_one_at_65' | 'one_at_90' | null;
    review_status: string;
    alert_status: string;
    clip_status: string;
};
type Props = {
    camera: { id: number; name: string } | null;
    canTestCamera: boolean;
    archive: RecordedInterval[] | null;
    sightings: {
        data: Sighting[];
        next_page_url: string | null;
        prev_page_url: string | null;
    } | null;
    clipUsedBytes: number;
    clipBudgetBytes: number;
};

export default function DeerIndex({
    camera,
    canTestCamera,
    archive: recordings,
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
            kind: 'range',
            range,
            id: (previous?.id ?? 0) + 1,
        }));
    }

    function changeSpeed(speed: number) {
        if (playing?.kind === 'range' && speed > 16 !== playbackSpeed > 16) {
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

            {camera && (
                <section
                    ref={playbackPanel}
                    className="flex scroll-mt-4 flex-col gap-4 rounded-lg border p-4"
                >
                    <h2 className="text-lg font-semibold">Playback</h2>
                    {available ? (
                        <>
                            <ArchiveRangePicker
                                key={playing?.id}
                                available={available}
                                selected={
                                    playing?.kind === 'range'
                                        ? playing.range
                                        : undefined
                                }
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
                    {playing?.kind === 'range' && recordings && (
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
                    {playing?.kind === 'clip' && (
                        <video
                            key={playing.id}
                            src={playing.url}
                            controls
                            playsInline
                            preload="metadata"
                            className="aspect-video w-full rounded-md bg-black"
                            aria-label="Saved deer clip"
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
                                {playing?.kind === 'range' && (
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

            <section className="flex flex-col gap-4">
                <h2 className="text-lg font-semibold">Sightings</h2>
                {!sightings?.data.length && (
                    <p className="text-sm text-muted-foreground">
                        No sightings yet.
                    </p>
                )}
                <ul className="flex flex-col gap-3">
                    {sightings?.data.map((sighting) => (
                        <li
                            key={sighting.id}
                            className="flex flex-wrap items-center justify-between gap-3 rounded-lg border p-4"
                        >
                            <div className="flex flex-col gap-1">
                                <p className="font-medium">
                                    {dateFormat.format(
                                        new Date(sighting.started_at),
                                    )}
                                </p>
                                <p className="text-sm text-muted-foreground">
                                    {sighting.ended_at
                                        ? 'Ended ' +
                                          dateFormat.format(
                                              new Date(sighting.ended_at),
                                          )
                                        : 'In view'}
                                </p>
                                <p className="text-sm text-muted-foreground">
                                    {sighting.review_status} · Alert{' '}
                                    {sighting.alert_status} · Clip{' '}
                                    {sighting.clip_status === 'no-space'
                                        ? 'storage full'
                                        : sighting.clip_status}
                                    {sighting.confidence !== null &&
                                        ' · ' +
                                            Math.round(
                                                sighting.confidence * 100,
                                            ) +
                                            '% confidence'}
                                    {sighting.trigger_rule === 'two_at_75' &&
                                        ' · Triggered by two frames at 75%+'}
                                    {sighting.trigger_rule ===
                                        'one_at_85_one_at_65' &&
                                        ' · Triggered by an 85%+ frame and a 65%+ frame'}
                                    {sighting.trigger_rule === 'one_at_90' &&
                                        ' · Triggered by one 90%+ frame'}
                                </p>
                            </div>
                            <div className="flex flex-wrap gap-2">
                                {sighting.clip_status === 'ready' && (
                                    <>
                                        <Button
                                            variant="outline"
                                            onClick={() => {
                                                playbackPosition.current = null;
                                                setPlaying((previous) => ({
                                                    kind: 'clip',
                                                    url: clip.url(sighting.id),
                                                    id: (previous?.id ?? 0) + 1,
                                                }));
                                                playbackPanel.current?.scrollIntoView(
                                                    { block: 'start' },
                                                );
                                            }}
                                        >
                                            Play clip
                                        </Button>
                                        <Button
                                            variant="ghost"
                                            onClick={() => {
                                                if (
                                                    window.confirm(
                                                        'Delete this saved clip?',
                                                    )
                                                ) {
                                                    router.delete(
                                                        deleteClip.url(
                                                            sighting.id,
                                                        ),
                                                        {
                                                            preserveScroll: true,
                                                        },
                                                    );
                                                }
                                            }}
                                        >
                                            Delete clip
                                        </Button>
                                    </>
                                )}
                                {available &&
                                    Date.parse(sighting.started_at) >=
                                        available.start &&
                                    Date.parse(sighting.started_at) <
                                        available.end && (
                                        <Button
                                            variant="outline"
                                            onClick={() => {
                                                playRange({
                                                    start: Date.parse(
                                                        sighting.started_at,
                                                    ),
                                                    end: available.end,
                                                });
                                                playbackPanel.current?.scrollIntoView(
                                                    { block: 'start' },
                                                );
                                            }}
                                        >
                                            Open archive
                                        </Button>
                                    )}
                                {sighting.review_status !== 'manual' && (
                                    <Button
                                        variant="ghost"
                                        onClick={() =>
                                            router.patch(
                                                review.url(sighting.id),
                                                {
                                                    review_status:
                                                        sighting.review_status ===
                                                        'false-positive'
                                                            ? 'confirmed'
                                                            : 'false-positive',
                                                },
                                                { preserveScroll: true },
                                            )
                                        }
                                    >
                                        {sighting.review_status ===
                                        'false-positive'
                                            ? 'Confirm deer'
                                            : 'Mark false positive'}
                                    </Button>
                                )}
                            </div>
                        </li>
                    ))}
                </ul>
                <nav aria-label="Sighting pages" className="flex gap-3">
                    {sightings?.prev_page_url && (
                        <Link href={sightings.prev_page_url}>Newer</Link>
                    )}
                    {sightings?.next_page_url && (
                        <Link href={sightings.next_page_url}>Older</Link>
                    )}
                </nav>
            </section>
        </div>
    );
}
