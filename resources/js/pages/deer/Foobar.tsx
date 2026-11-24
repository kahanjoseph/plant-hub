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
    trigger_rule: 'two_at_75' | 'one_at_85_one_at_65' | null;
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
    return (
        <div>
            <h1>Foobar Page</h1>
            <pre>{JSON.stringify({ camera, canTestCamera, recordings, sightings, clipUsedBytes, clipBudgetBytes }, null, 2)}</pre>
        </div>
    )
}
