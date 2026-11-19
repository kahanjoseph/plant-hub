import { Head, Link, router, useForm } from '@inertiajs/react';
import { useRef, useState } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { archive, clip, deleteClip, review, store } from '@/routes/deer';

type TimeRange = { start: string; end: string };
type Sighting = {
    id: number;
    started_at: string;
    ended_at: string | null;
    confidence: number | null;
    review_status: string;
    alert_status: string;
    clip_status: string;
};
type Props = {
    camera: { id: number; name: string } | null;
    archive: TimeRange[] | null;
    sightings: {
        data: Sighting[];
        next_page_url: string | null;
        prev_page_url: string | null;
    } | null;
    clipUsedBytes: number;
    clipBudgetBytes: number;
};

const dateFormat = new Intl.DateTimeFormat(undefined, {
    dateStyle: 'medium',
    timeStyle: 'medium',
});

function localInput(date: Date): string {
    const local = new Date(date.getTime() - date.getTimezoneOffset() * 60_000);
    return local.toISOString().slice(0, 19);
}

export default function DeerIndex({
    camera,
    archive: recordings,
    sightings,
    clipUsedBytes,
    clipBudgetBytes,
}: Props) {
    const [playbackTime, setPlaybackTime] = useState('');
    const [playing, setPlaying] = useState<{
        url: string;
        start: string | null;
    }>();
    const [videoError, setVideoError] = useState(false);
    const video = useRef<HTMLVideoElement>(null);
    const form = useForm({
        camera_id: camera?.id,
        started_at: '',
        ended_at: '',
    });

    function playArchive(start: string) {
        if (!camera) {
            return;
        }

        setVideoError(false);
        setPlaying({
            start,
            url: archive.url(camera.id, { query: { start, duration: 120 } }),
        });
    }

    function markPlayback(field: 'started_at' | 'ended_at') {
        if (playing?.start && video.current) {
            const instant =
                new Date(playing.start).getTime() +
                video.current.currentTime * 1000;
            form.setData(field, localInput(new Date(instant)));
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
                <p className="text-sm text-muted-foreground">
                    {(clipUsedBytes / 1024 ** 3).toFixed(2)} of{' '}
                    {clipBudgetBytes / 1024 ** 3} GiB used for saved clips
                </p>
            </header>

            {camera && (
                <section className="flex flex-col gap-4 rounded-lg border p-4">
                    <h2 className="text-lg font-semibold">Playback</h2>
                    <form
                        className="flex flex-wrap items-end gap-3"
                        onSubmit={(event) => {
                            event.preventDefault();
                            playArchive(new Date(playbackTime).toISOString());
                        }}
                    >
                        <div className="flex flex-col gap-2">
                            <Label htmlFor="playback-time">Jump to time</Label>
                            <Input
                                id="playback-time"
                                type="datetime-local"
                                step="1"
                                required
                                value={playbackTime}
                                onChange={(event) =>
                                    setPlaybackTime(event.target.value)
                                }
                            />
                        </div>
                        <Button type="submit">Play from time</Button>
                    </form>
                    {recordings === null && (
                        <p className="text-sm text-muted-foreground">
                            Camera archive unavailable.
                        </p>
                    )}
                    {recordings?.length === 0 && (
                        <p className="text-sm text-muted-foreground">
                            No footage is available yet.
                        </p>
                    )}
                    {!!recordings?.length && (
                        <details className="text-sm">
                            <summary className="cursor-pointer">
                                Recorded intervals
                            </summary>
                            <ul className="flex max-h-52 flex-col items-start gap-2 overflow-auto py-2">
                                {recordings.map(({ start, end }) => (
                                    <li key={start}>
                                        <Button
                                            variant="link"
                                            className="h-auto p-0"
                                            onClick={() => playArchive(start)}
                                        >
                                            {dateFormat.format(new Date(start))}{' '}
                                            – {dateFormat.format(new Date(end))}
                                        </Button>
                                    </li>
                                ))}
                            </ul>
                        </details>
                    )}
                    {playing && (
                        <video
                            key={playing.url}
                            ref={video}
                            src={playing.url}
                            controls
                            playsInline
                            preload="metadata"
                            onError={() => setVideoError(true)}
                            className="aspect-video w-full rounded-md bg-black"
                            aria-label="Camera footage"
                        />
                    )}
                    {videoError && (
                        <p role="alert">
                            Playback is unavailable for this selection.
                        </p>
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
                                {playing?.start && (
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
                                </p>
                            </div>
                            <div className="flex flex-wrap gap-2">
                                {sighting.clip_status === 'ready' && (
                                    <>
                                        <Button
                                            variant="outline"
                                            onClick={() => {
                                                setVideoError(false);
                                                setPlaying({
                                                    url: clip.url(sighting.id),
                                                    start: null,
                                                });
                                                video.current?.scrollIntoView({
                                                    block: 'center',
                                                });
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
                                {Date.parse(sighting.started_at) >=
                                    Date.now() - 48 * 3600_000 && (
                                    <Button
                                        variant="outline"
                                        onClick={() =>
                                            playArchive(sighting.started_at)
                                        }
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
