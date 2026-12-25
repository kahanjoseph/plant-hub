import { router } from '@inertiajs/react';
import { ModelRuns } from '@/components/deer/model-runs';
import type { ModelRun } from '@/components/deer/model-runs';
import {
    Accordion,
    AccordionContent,
    AccordionItem,
    AccordionTrigger,
} from '@/components/ui/accordion';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { recordingTime } from '@/lib/archive-review';
import { percent, speciesName } from '@/lib/species';
import { clip, deleteClip, frame as frameImage, review } from '@/routes/deer';

type SightingFrame = {
    position: number;
    observed_at: string;
    deer_confidence: number;
    guesses: { label: string; score: number }[];
    has_image: boolean;
};
export type SightingKind = 'deer' | 'person' | 'animal';
export type Sighting = {
    id: number;
    kind: SightingKind;
    started_at: string;
    ended_at: string | null;
    confidence: number | null;
    trigger_rule: keyof typeof triggerRules | null;
    review_status: string;
    alert_status: string;
    clip_status: string;
    frames: SightingFrame[];
    model_runs: ModelRun[];
};
type Props = {
    sightings: Sighting[];
    models: Record<string, string>;
    canOpenArchive: (sighting: Sighting) => boolean;
    onOpenArchive: (sighting: Sighting) => void;
};

export const kindNames: Record<SightingKind, string> = {
    deer: 'Deer',
    person: 'Person',
    animal: 'Other animal',
};
const reviewBadges: Record<
    string,
    { label: string; variant: 'default' | 'secondary' | 'outline' }
> = {
    unreviewed: { label: 'Needs review', variant: 'default' },
    confirmed: { label: 'Confirmed', variant: 'secondary' },
    'false-positive': { label: 'False alarm', variant: 'outline' },
    manual: { label: 'Added by hand', variant: 'secondary' },
};
const triggerRules = {
    two_at_65: 'Two frames at 65% or higher',
    two_at_75: 'Two frames at 75% or higher',
    one_at_85_one_at_65: 'One frame at 85% or higher and one at 65% or higher',
    one_at_90: 'One frame at 90% or higher',
};
const FALSE_ALARM = 'false-alarm';
const clipMessages: Record<string, string> = {
    waiting: 'The clip is saved once the visit ends.',
    pending: 'The clip is being saved.',
    deleted: 'The clip was deleted.',
    'no-space': 'There was no storage left for this clip.',
    unavailable: 'The clip could not be saved.',
};
const dayFormat = new Intl.DateTimeFormat(undefined, {
    weekday: 'short',
    month: 'short',
    day: 'numeric',
});
const timeFormat = new Intl.DateTimeFormat(undefined, { timeStyle: 'medium' });

function duration({ started_at, ended_at }: Sighting) {
    if (!ended_at) {
        return 'In view now';
    }
    const seconds = Math.round(
        (Date.parse(ended_at) - Date.parse(started_at)) / 1000,
    );
    if (seconds < 1) {
        return 'Under 1 sec';
    }

    return seconds < 60
        ? `${seconds} sec`
        : `${Math.floor(seconds / 60)} min ${seconds % 60} sec`;
}

export function SightingAccordion({
    sightings,
    models,
    canOpenArchive,
    onOpenArchive,
}: Props) {
    return (
        <Accordion
            type="single"
            collapsible
            className="rounded-lg border bg-card"
        >
            {sightings.map((sighting) => {
                const status = reviewBadges[sighting.review_status];
                const started = new Date(sighting.started_at);

                return (
                    <AccordionItem
                        key={sighting.id}
                        value={String(sighting.id)}
                        className="px-4"
                    >
                        <AccordionTrigger className="items-center hover:no-underline">
                            <span className="flex flex-1 flex-wrap items-center gap-x-3 gap-y-1">
                                <span className="min-w-40">
                                    <span className="text-muted-foreground">
                                        {dayFormat.format(started)}
                                    </span>{' '}
                                    {timeFormat.format(started)}
                                </span>
                                <span>{kindNames[sighting.kind]}</span>
                                <span className="font-normal text-muted-foreground">
                                    {duration(sighting)}
                                    {sighting.confidence !== null &&
                                        ` · ${percent(sighting.confidence)} sure`}
                                </span>
                                <Badge
                                    variant={status?.variant ?? 'outline'}
                                    className="sm:ml-auto"
                                >
                                    {status?.label ?? sighting.review_status}
                                </Badge>
                            </span>
                        </AccordionTrigger>
                        <AccordionContent className="flex flex-col gap-6">
                            <SightingDetails
                                sighting={sighting}
                                models={models}
                                onOpenArchive={
                                    canOpenArchive(sighting)
                                        ? () => onOpenArchive(sighting)
                                        : undefined
                                }
                            />
                        </AccordionContent>
                    </AccordionItem>
                );
            })}
        </Accordion>
    );
}

function SightingDetails({
    sighting,
    models,
    onOpenArchive,
}: {
    sighting: Sighting;
    models: Record<string, string>;
    onOpenArchive?: () => void;
}) {
    const details = [
        ['Started', recordingTime.format(new Date(sighting.started_at))],
        [
            'Ended',
            sighting.ended_at
                ? recordingTime.format(new Date(sighting.ended_at))
                : 'Still in view',
        ],
        [
            'Triggered by',
            sighting.trigger_rule
                ? triggerRules[sighting.trigger_rule]
                : 'Not recorded',
        ],
        ...(sighting.kind === 'deer' ? [['Alert', sighting.alert_status]] : []),
    ];

    function setType(type: string) {
        router.patch(
            review.url(sighting.id),
            type === FALSE_ALARM
                ? { review_status: 'false-positive' }
                : { review_status: 'confirmed', kind: type },
            { preserveScroll: true, preserveState: true },
        );
    }

    return (
        <>
            {sighting.clip_status === 'ready' ? (
                <video
                    src={clip.url(sighting.id)}
                    controls
                    playsInline
                    preload="metadata"
                    className="aspect-video w-full rounded-md bg-black"
                    aria-label="Saved clip"
                />
            ) : (
                <p className="rounded-md bg-muted p-4 text-muted-foreground">
                    {clipMessages[sighting.clip_status] ?? 'No clip saved.'}
                </p>
            )}

            {sighting.review_status !== 'manual' && (
                <section className="flex flex-col gap-3">
                    <h3 className="font-medium">What triggered it</h3>
                    {sighting.frames.length ? (
                        <ul className="grid gap-4 sm:grid-cols-2">
                            {sighting.frames.map((frame) => (
                                <TriggerFrame
                                    key={frame.position}
                                    sightingId={sighting.id}
                                    frame={frame}
                                />
                            ))}
                        </ul>
                    ) : (
                        <p className="text-muted-foreground">
                            The trigger frames were not saved for this sighting.
                        </p>
                    )}
                </section>
            )}

            {(sighting.clip_status === 'ready' ||
                sighting.model_runs.length > 0) && (
                <ModelRuns sighting={sighting} models={models} />
            )}

            <dl className="grid gap-x-6 gap-y-3 sm:grid-cols-2">
                {details.map(([term, value]) => (
                    <div key={term}>
                        <dt className="text-muted-foreground">{term}</dt>
                        <dd className="first-letter:uppercase">{value}</dd>
                    </div>
                ))}
            </dl>

            <div className="flex flex-wrap gap-2">
                <Select
                    value={
                        sighting.review_status === 'false-positive'
                            ? FALSE_ALARM
                            : sighting.kind
                    }
                    onValueChange={setType}
                >
                    <SelectTrigger className="w-44" aria-label="Type">
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        {Object.entries(kindNames).map(([value, name]) => (
                            <SelectItem key={value} value={value}>
                                {name}
                            </SelectItem>
                        ))}
                        {sighting.review_status !== 'manual' && (
                            <SelectItem value={FALSE_ALARM}>
                                False alarm
                            </SelectItem>
                        )}
                    </SelectContent>
                </Select>
                {sighting.review_status === 'unreviewed' && (
                    <Button onClick={() => setType(sighting.kind)}>
                        Confirm
                    </Button>
                )}
                {onOpenArchive && (
                    <Button variant="outline" onClick={onOpenArchive}>
                        Open in archive
                    </Button>
                )}
                {sighting.clip_status === 'ready' && (
                    <DeleteClip sightingId={sighting.id} />
                )}
            </div>
        </>
    );
}

function TriggerFrame({
    sightingId,
    frame,
}: {
    sightingId: number;
    frame: SightingFrame;
}) {
    const time = timeFormat.format(new Date(frame.observed_at));
    const url = frameImage.url({ sighting: sightingId, frame: frame.position });

    return (
        <li className="flex flex-col gap-2">
            {frame.has_image ? (
                <a href={url} target="_blank" rel="noreferrer">
                    <img
                        src={url}
                        alt={`Camera frame at ${time}`}
                        loading="lazy"
                        className="aspect-video w-full rounded-md bg-muted object-cover"
                    />
                </a>
            ) : (
                <p className="flex aspect-video items-center justify-center rounded-md bg-muted text-muted-foreground">
                    Image not saved
                </p>
            )}
            <p className="text-muted-foreground">{time}</p>
            <ul>
                {frame.guesses.map(({ label, score }) => (
                    <li key={label} className="flex justify-between gap-3">
                        <span className="first-letter:uppercase">
                            {speciesName(label)}
                        </span>
                        <span className="tabular-nums">{percent(score)}</span>
                    </li>
                ))}
            </ul>
        </li>
    );
}

function DeleteClip({ sightingId }: { sightingId: number }) {
    return (
        <Dialog>
            <DialogTrigger asChild>
                <Button variant="ghost">Delete clip</Button>
            </DialogTrigger>
            <DialogContent>
                <DialogTitle>Delete this clip?</DialogTitle>
                <DialogDescription>
                    The video is removed for good. The sighting stays in the
                    list.
                </DialogDescription>
                <DialogFooter className="gap-2">
                    <DialogClose asChild>
                        <Button variant="secondary">Keep clip</Button>
                    </DialogClose>
                    <DialogClose asChild>
                        <Button
                            variant="destructive"
                            onClick={() =>
                                router.delete(deleteClip.url(sightingId), {
                                    preserveScroll: true,
                                    preserveState: true,
                                })
                            }
                        >
                            Delete clip
                        </Button>
                    </DialogClose>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
