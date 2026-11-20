import { Maximize, Pause, Play, Volume2, VolumeX } from 'lucide-react';
import { useEffect, useEffectEvent, useMemo, useRef, useState } from 'react';
import type { RefObject } from 'react';
import { Button } from '@/components/ui/button';
import { Slider } from '@/components/ui/slider';
import { useArchiveMedia } from '@/hooks/use-archive-media';
import { recordedSpans, recordingTime, segmentAt } from '@/lib/archive-review';
import type { RecordedInterval, ReviewRange } from '@/lib/archive-review';
import { archive } from '@/routes/deer';

type Props = {
    camera: number;
    recordings: RecordedInterval[];
    range: ReviewRange;
    speed: number;
    position: RefObject<number | null>;
    startAt?: number;
    autoplay?: boolean;
    running: RefObject<boolean>;
};

const playbackRates = [4, 8, 12, 16];
const scanRates = [24, 36, 48, 56, 64];

function segmentUrl(
    camera: number,
    segment: NonNullable<ReturnType<typeof segmentAt>>,
    scan: boolean,
) {
    return archive.url(camera, {
        query: {
            start: segment.timestamp,
            duration: (segment.end - segment.start) / 1000,
            scan: scan ? 1 : undefined,
        },
    });
}

export function ArchivePlayer({
    camera,
    recordings,
    range,
    speed,
    position,
    startAt = range.start,
    autoplay = true,
    running,
}: Props) {
    const scan = speed > 16;
    const timeScale = scan ? 4 : 1;
    const segmentSeconds = scan ? 85 : 30;
    const spans = useMemo(
        () => recordedSpans(recordings, range),
        [recordings, range],
    );
    const [segment, setSegment] = useState(() =>
        segmentAt(spans, startAt, segmentSeconds),
    );
    const [playhead, setPlayhead] = useState(segment?.start ?? startAt);
    const [scrubTime, setScrubTime] = useState<number>();
    const [attempt, setAttempt] = useState(0);
    const [wantsPlay, setWantsPlay] = useState(autoplay);
    const [priming, setPriming] = useState(true);
    const [muted, setMuted] = useState(true);
    const [finished, setFinished] = useState(false);
    const [buffering, setBuffering] = useState(false);
    const [waitingForNext, setWaitingForNext] = useState(false);
    const [failedPreview, setFailedPreview] = useState<string>();
    const [error, setError] = useState('');
    const [notice, setNotice] = useState(
        segment && segment.start > startAt
            ? `Footage starts at ${recordingTime.format(segment.start)}.`
            : '',
    );
    const screen = useRef<HTMLDivElement>(null);
    const video = useRef<HTMLVideoElement>(null);
    const nextVideo = useRef<HTMLVideoElement>(null);
    const endedVideo = useRef<HTMLVideoElement | null>(null);
    const { urls, next } = useMemo(() => {
        const sections = [];
        const limit = scan ? 9 : 4;
        for (
            let section = segment;
            section && sections.length < limit;
            section = segmentAt(spans, section.end, segmentSeconds)
        ) {
            sections.push(section);
        }

        return {
            urls: sections.map((section) => segmentUrl(camera, section, scan)),
            next: sections[1],
        };
    }, [camera, scan, segment, segmentSeconds, spans]);
    const [url, nextUrl] = urls;
    const downloads = useArchiveMedia(urls, attempt, !scan);
    const [media, nextMedia] = downloads;
    const upcoming = downloads.slice(1);
    const bufferEnd = upcoming.findIndex((download) => !download);
    const bufferRates = scan ? scanRates : playbackRates;
    const currentSpeed =
        bufferEnd === -1
            ? speed
            : Math.min(
                  speed,
                  bufferRates[Math.min(bufferEnd, bufferRates.length - 1)],
              );
    const startupChunks = scan ? 5 : speed >= 16 ? 3 : speed >= 8 ? 2 : 1;
    const readyToStart =
        !priming ||
        downloads
            .slice(0, startupChunks)
            .every((download) => download !== undefined);
    const loading = !!segment && media === undefined;
    const nextFailed =
        waitingForNext &&
        (nextMedia === null || (nextUrl && failedPreview === nextUrl));
    const failed = media === null || !!error || !!nextFailed;
    const handleStall = useEffectEvent(() => {
        const player = video.current;
        if (player && reachedEnd(player)) {
            continuePlayback(player);
            return;
        }
        player?.pause();
        updateIntent(false);
        setError(
            'Playback stalled. Try a lower speed or resume from this time.',
        );
    });

    useEffect(() => {
        if (video.current) {
            video.current.playbackRate = currentSpeed / timeScale;
        }
    }, [currentSpeed, timeScale]);

    const activateVideo = useEffectEvent(() => {
        if (video.current && video.current.readyState >= 2) {
            prepareVideo(video.current);
        }
    });
    useEffect(() => {
        activateVideo();
    }, [url, media, attempt, readyToStart]);

    const advanceWhenReady = useEffectEvent(() => {
        if (
            waitingForNext &&
            segment &&
            (nextVideo.current?.readyState ?? 0) >= 2
        ) {
            moveTo(segment.end, 'advance');
        }
    });
    useEffect(() => {
        advanceWhenReady();
    }, [waitingForNext, nextMedia]);

    useEffect(() => {
        if (!buffering || !wantsPlay || loading || failed) {
            return;
        }

        const timer = window.setTimeout(() => handleStall(), 6000);

        return () => window.clearTimeout(timer);
    }, [buffering, wantsPlay, loading, failed, media]);

    function updateIntent(playing: boolean) {
        running.current = playing;
        setWantsPlay(playing);
    }

    function moveTo(time: number, mode: 'seek' | 'advance' | 'retry' = 'seek') {
        const target = segmentAt(spans, time, segmentSeconds);
        if (!target) {
            setNotice('There is no later footage in this range.');
            return;
        }

        setError('');
        setBuffering(false);
        setWaitingForNext(false);
        setFailedPreview(undefined);
        setFinished(false);
        setNotice(
            target.start > time
                ? `Next footage starts at ${recordingTime.format(target.start)}.`
                : '',
        );
        setPlayhead(target.start);

        if (
            mode === 'seek' &&
            video.current &&
            !failed &&
            segment &&
            target.start >= segment.start &&
            target.start < segment.end
        ) {
            endedVideo.current = null;
            video.current.currentTime =
                (target.start - segment.start) / 1000 / timeScale;
            position.current = target.start;
            return;
        }

        position.current = null;
        setSegment(target);
        if (mode !== 'advance') {
            setAttempt((value) => value + 1);
            setPriming(true);
        }
    }

    function seekTo(time: number) {
        const requested = Math.min(
            time,
            Math.max(range.start, range.end - 1000),
        );
        const span = spans.find(({ end }) => requested < end);
        // Leave enough footage for the browser to load when seeking to the end.
        const target = span
            ? Math.min(requested, Math.max(span.start, span.end - 1000))
            : requested;
        moveTo(target);
    }

    function reachedEnd(player: HTMLVideoElement) {
        if (
            !segment ||
            player.readyState < 2 ||
            !Number.isFinite(player.duration)
        ) {
            return false;
        }

        const expectedDuration =
            (segment.end - segment.start) / 1000 / timeScale;
        return (
            player.currentTime >=
            Math.min(player.duration, expectedDuration) - 0.04
        );
    }

    function continuePlayback(player: HTMLVideoElement) {
        if (
            !segment ||
            player !== video.current ||
            player === endedVideo.current
        ) {
            return;
        }
        endedVideo.current = player;

        // Recordings end on a frame boundary, which may be just before the requested time.
        if (
            player.currentTime * 1000 * timeScale <
            segment.end - segment.start - (scan ? 3_000 : 500)
        ) {
            player.pause();
            updateIntent(false);
            setError(
                'This video ended before the next recording segment. Resume from your current time.',
            );
            return;
        }
        if (!next) {
            player.pause();
            setFinished(true);
            updateIntent(false);
            setNotice('End of the available footage in this range.');
            return;
        }
        player.pause();
        if ((nextVideo.current?.readyState ?? 0) >= 2) {
            moveTo(segment.end, 'advance');
        } else {
            setWaitingForNext(true);
        }
    }

    function prepareVideo(player: HTMLVideoElement) {
        if (player === endedVideo.current) {
            return;
        }
        player.playbackRate = currentSpeed / timeScale;
        position.current ??= segment?.start ?? null;
        if (wantsPlay && readyToStart && player.paused) {
            setPriming(false);
            startVideo(player);
        }
    }

    function startVideo(player: HTMLVideoElement) {
        void player.play().catch((reason: unknown) => {
            if (
                reason instanceof DOMException &&
                reason.name === 'AbortError'
            ) {
                return;
            }
            if (video.current !== player) {
                return;
            }
            updateIntent(false);
            setNotice('Press Play to resume reviewing.');
        });
    }

    if (!segment) {
        return (
            <p role="status" className="text-sm text-muted-foreground">
                No footage is available in this range.
            </p>
        );
    }

    const timelineDuration = range.end - range.start;
    return (
        <div className="grid gap-3">
            <div
                ref={screen}
                className="relative aspect-video overflow-hidden rounded-md bg-black"
            >
                {[
                    { address: url, src: media, active: true },
                    { address: nextUrl, src: nextMedia, active: false },
                ].map(
                    ({ address, src, active }) =>
                        address && (
                            <video
                                key={`${attempt}:${address}`}
                                ref={active ? video : nextVideo}
                                src={src ?? undefined}
                                preload="auto"
                                playsInline
                                muted={!active || muted}
                                aria-label={
                                    active ? 'Camera footage' : undefined
                                }
                                aria-hidden={!active}
                                className={
                                    active
                                        ? 'absolute inset-0 size-full'
                                        : 'pointer-events-none absolute inset-0 size-full opacity-0'
                                }
                                onCanPlay={(event) => {
                                    if (active) {
                                        prepareVideo(event.currentTarget);
                                    } else if (waitingForNext) {
                                        moveTo(segment.end, 'advance');
                                    }
                                }}
                                onTimeUpdate={
                                    active
                                        ? (event) => {
                                              const player =
                                                  event.currentTarget;
                                              if (player.readyState === 0) {
                                                  return;
                                              }
                                              const now = Math.min(
                                                  segment.end,
                                                  segment.start +
                                                      player.currentTime *
                                                          1000 *
                                                          timeScale,
                                              );
                                              position.current = now;
                                              setPlayhead(now);
                                              if (
                                                  wantsPlay &&
                                                  ((buffering &&
                                                      reachedEnd(player)) ||
                                                      (scan &&
                                                          now >= segment.end))
                                              ) {
                                                  continuePlayback(player);
                                              }
                                          }
                                        : undefined
                                }
                                onWaiting={
                                    active
                                        ? (event) => {
                                              // At high speed Chrome can wait at the last frame without firing ended.
                                              if (
                                                  wantsPlay &&
                                                  reachedEnd(
                                                      event.currentTarget,
                                                  )
                                              ) {
                                                  continuePlayback(
                                                      event.currentTarget,
                                                  );
                                              } else {
                                                  setBuffering(true);
                                              }
                                          }
                                        : undefined
                                }
                                onPlaying={
                                    active
                                        ? () => setBuffering(false)
                                        : undefined
                                }
                                onEnded={
                                    active
                                        ? (event) =>
                                              continuePlayback(
                                                  event.currentTarget,
                                              )
                                        : undefined
                                }
                                onError={() => {
                                    if (active) {
                                        setError(
                                            'The browser could not play this section.',
                                        );
                                    } else {
                                        setFailedPreview(address);
                                    }
                                }}
                            />
                        ),
                )}
                {loading && (
                    <div
                        role="status"
                        className="absolute inset-0 grid place-items-center text-sm text-white"
                    >
                        Loading footage…
                    </div>
                )}
            </div>
            <div className="grid gap-2">
                <Slider
                    aria-label="Recording timeline"
                    aria-valuetext={recordingTime.format(scrubTime ?? playhead)}
                    min={range.start}
                    max={range.end}
                    step={1000}
                    value={[Math.round(scrubTime ?? playhead)]}
                    onValueChange={([time]) => setScrubTime(time)}
                    onValueCommit={([time]) => {
                        seekTo(time);
                        // Radix reports the draft value after committing a keyboard seek.
                        queueMicrotask(() => setScrubTime(undefined));
                    }}
                />
                <div
                    className="relative h-1 rounded-full bg-muted"
                    aria-hidden="true"
                >
                    {spans.map((span) => (
                        <div
                            key={span.start}
                            className="absolute h-full rounded-full bg-primary/50"
                            style={{
                                left: `${((span.start - range.start) / timelineDuration) * 100}%`,
                                width: `${((span.end - span.start) / timelineDuration) * 100}%`,
                            }}
                        />
                    ))}
                </div>
                <div className="flex flex-wrap justify-between gap-x-3 text-xs text-muted-foreground">
                    <time dateTime={new Date(range.start).toISOString()}>
                        {recordingTime.format(range.start)}
                    </time>
                    <time dateTime={new Date(range.end).toISOString()}>
                        {recordingTime.format(range.end)}
                    </time>
                </div>
            </div>
            <div className="flex flex-wrap items-center gap-2">
                <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    disabled={failed}
                    onClick={() => {
                        if (finished) {
                            moveTo(range.start, 'retry');
                            updateIntent(true);
                        } else if (wantsPlay) {
                            video.current?.pause();
                            updateIntent(false);
                            setBuffering(false);
                        } else {
                            updateIntent(true);
                            if (
                                !waitingForNext &&
                                readyToStart &&
                                (video.current?.readyState ?? 0) >= 2 &&
                                video.current
                            ) {
                                setPriming(false);
                                startVideo(video.current);
                            }
                        }
                    }}
                >
                    {wantsPlay && !finished ? <Pause /> : <Play />}
                    {finished ? 'Replay' : wantsPlay ? 'Pause' : 'Play'}
                </Button>
                {!scan && (
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        aria-label={muted ? 'Unmute footage' : 'Mute footage'}
                        onClick={() => setMuted(!muted)}
                    >
                        {muted ? <VolumeX /> : <Volume2 />}
                    </Button>
                )}
                <Button
                    type="button"
                    variant="ghost"
                    size="icon"
                    aria-label="Full screen"
                    onClick={() => {
                        void screen.current
                            ?.requestFullscreen?.()
                            .catch(() => {});
                    }}
                >
                    <Maximize />
                </Button>
                <time
                    className="text-sm tabular-nums"
                    dateTime={new Date(scrubTime ?? playhead).toISOString()}
                >
                    {recordingTime.format(scrubTime ?? playhead)}
                </time>
            </div>
            {failed ? (
                <div
                    role="alert"
                    className="flex flex-wrap items-center gap-2 text-sm"
                >
                    <p>
                        {error ||
                            'This section of footage could not be loaded.'}
                    </p>
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        onClick={() => {
                            updateIntent(true);
                            moveTo(
                                waitingForNext ? segment.end : playhead,
                                'retry',
                            );
                        }}
                    >
                        Resume here
                    </Button>
                </div>
            ) : (
                <p role="status" className="text-sm text-muted-foreground">
                    {waitingForNext && wantsPlay
                        ? 'Buffering the next section…'
                        : !readyToStart && wantsPlay && !loading
                          ? scan
                              ? 'Preparing the scan buffer…'
                              : 'Preparing playback…'
                          : buffering && wantsPlay && !loading
                            ? 'Buffering footage…'
                            : notice ||
                              (wantsPlay && currentSpeed < speed
                                  ? `Playing at ${currentSpeed}× while the buffer refills.`
                                  : '')}
                </p>
            )}
        </div>
    );
}
