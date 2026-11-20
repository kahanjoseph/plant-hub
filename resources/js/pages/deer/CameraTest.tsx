import { Head, Link, router, useHttp } from '@inertiajs/react';
import { ArrowLeft, ExternalLink, Volume2 } from 'lucide-react';
import { useState } from 'react';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardFooter,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Slider } from '@/components/ui/slider';
import { index, live, runCameraTest } from '@/routes/deer';

type Props = {
    camera: { id: number; name: string };
    lightOn: boolean;
    deterrentArmed: boolean;
};

type Action = 'light' | 'sound' | 'deterrent';
type Sound = 'bark' | 'beep';
type Result = { message: string; failed: boolean };

function errorMessage(body: string, status: number): string {
    if (status === 429) {
        return 'Too many camera tests. Wait a minute and try again.';
    }

    try {
        const data: unknown = JSON.parse(body);
        if (
            data &&
            typeof data === 'object' &&
            'message' in data &&
            typeof data.message === 'string'
        ) {
            return data.message;
        }
    } catch {
        // An upstream error may have an HTML response.
    }

    return 'The camera test could not be completed.';
}

function CameraSwitch({
    label,
    checked,
    disabled,
    pending,
    onToggle,
}: {
    label: string;
    checked: boolean;
    disabled: boolean;
    pending: boolean;
    onToggle: () => void;
}) {
    return (
        <>
            <Button
                type="button"
                role="switch"
                aria-label={label}
                aria-checked={checked}
                variant="outline"
                className="group h-6 w-11 justify-start rounded-full p-0.5 aria-checked:border-primary aria-checked:bg-primary"
                disabled={disabled}
                onClick={onToggle}
            >
                <span
                    aria-hidden="true"
                    className="size-4 shrink-0 rounded-full bg-muted-foreground transition-transform group-aria-checked:translate-x-5 group-aria-checked:bg-primary-foreground"
                />
            </Button>
            <span aria-hidden="true" className="text-sm font-medium">
                {pending ? 'Updating…' : checked ? 'On' : 'Off'}
            </span>
        </>
    );
}

export default function CameraTest({
    camera,
    lightOn: initialLightOn,
    deterrentArmed: initialDeterrentArmed,
}: Props) {
    const { data, setData, submit, transform } = useHttp<
        { sound: Sound; volume: number },
        { message: string; lightOn: boolean; deterrentArmed: boolean }
    >({ sound: 'bark', volume: 15 });
    const [lightOn, setLightOn] = useState(initialLightOn);
    const [deterrentArmed, setDeterrentArmed] = useState(initialDeterrentArmed);
    const [active, setActive] = useState<Action>();
    const [result, setResult] = useState<Result>();

    async function testCamera(action: Action) {
        setActive(action);
        setResult(undefined);
        transform((fields) =>
            action === 'sound'
                ? fields
                : {
                      enabled: action === 'light' ? !lightOn : !deterrentArmed,
                  },
        );

        try {
            const response = await submit(runCameraTest({ action }), {
                onHttpException: ({ data, status }) => {
                    setResult({
                        message: errorMessage(data, status),
                        failed: true,
                    });

                    return false;
                },
            });
            setLightOn(response.lightOn);
            setDeterrentArmed(response.deterrentArmed);
            setResult({ message: response.message, failed: false });
        } catch {
            if (action !== 'sound') {
                router.reload({
                    only: ['lightOn', 'deterrentArmed'],
                    onSuccess: (page) => {
                        setLightOn(page.props.lightOn === true);
                        setDeterrentArmed(page.props.deterrentArmed === true);
                    },
                });
            }

            setResult(
                (current) =>
                    current ?? {
                        message: 'The camera test could not be completed.',
                        failed: true,
                    },
            );
        } finally {
            setActive(undefined);
        }
    }

    return (
        <main className="mx-auto flex w-full max-w-5xl flex-col gap-6 p-5 md:p-8">
            <Head title="Test camera" />
            <header className="flex flex-wrap items-center justify-between gap-4">
                <div className="flex flex-col items-start gap-2">
                    <Button asChild variant="ghost" size="sm" className="-ml-2">
                        <Link href={index()}>
                            <ArrowLeft /> Deer
                        </Link>
                    </Button>
                    <h1 className="text-3xl font-semibold tracking-tight">
                        Test camera
                    </h1>
                    <p className="text-muted-foreground">{camera.name}</p>
                </div>
                <Button asChild variant="outline">
                    <a
                        href={live.url(
                            { camera: camera.id, asset: 'player' },
                            { query: { autoplay: true, muted: true } },
                        )}
                        target="_blank"
                        rel="noopener noreferrer"
                    >
                        View live camera <ExternalLink />
                    </a>
                </Button>
            </header>

            <div className="grid gap-4 sm:grid-cols-2">
                <Card className="sm:col-span-2">
                    <CardHeader>
                        <CardTitle>Automatic deer deterrent</CardTitle>
                        <CardDescription>
                            A new sighting triggers five seconds of white light
                            and two plays of the dog bark at full volume.
                        </CardDescription>
                    </CardHeader>
                    <CardFooter className="gap-3">
                        <CameraSwitch
                            label="Automatic deer deterrent"
                            checked={deterrentArmed}
                            disabled={active !== undefined}
                            pending={active === 'deterrent'}
                            onToggle={() => void testCamera('deterrent')}
                        />
                    </CardFooter>
                </Card>
                <Card>
                    <CardHeader>
                        <CardTitle>White light</CardTitle>
                        <CardDescription>
                            Turn on the white light for testing. Switching it
                            off restores the previous lighting mode.
                        </CardDescription>
                    </CardHeader>
                    <CardFooter className="gap-3">
                        <CameraSwitch
                            label="White light test"
                            checked={lightOn}
                            disabled={active !== undefined}
                            pending={active === 'light'}
                            onToggle={() => void testCamera('light')}
                        />
                    </CardFooter>
                </Card>
                <Card>
                    <CardHeader>
                        <CardTitle>Camera speaker</CardTitle>
                        <CardDescription>
                            Play a short test sound outdoors.
                        </CardDescription>
                    </CardHeader>
                    <CardContent className="flex flex-col gap-5">
                        <div className="flex flex-col gap-2">
                            <Label htmlFor="camera-test-sound">Sound</Label>
                            <Select
                                value={data.sound}
                                onValueChange={(value) =>
                                    setData(
                                        'sound',
                                        value === 'beep' ? 'beep' : 'bark',
                                    )
                                }
                                disabled={active !== undefined}
                            >
                                <SelectTrigger
                                    id="camera-test-sound"
                                    className="w-full"
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="bark">
                                        Dog bark
                                    </SelectItem>
                                    <SelectItem value="beep">Beep</SelectItem>
                                </SelectContent>
                            </Select>
                        </div>
                        <div className="flex flex-col gap-3">
                            <div className="flex items-center justify-between gap-3">
                                <span className="text-sm font-medium">
                                    Volume
                                </span>
                                <span className="text-sm text-muted-foreground tabular-nums">
                                    {data.volume}%
                                </span>
                            </div>
                            <Slider
                                aria-label="Speaker volume"
                                aria-valuetext={`${data.volume}%`}
                                min={1}
                                max={100}
                                value={[data.volume]}
                                onValueChange={([volume]) =>
                                    setData('volume', volume)
                                }
                                disabled={active !== undefined}
                            />
                        </div>
                    </CardContent>
                    <CardFooter>
                        <Button
                            type="button"
                            disabled={active !== undefined}
                            onClick={() => void testCamera('sound')}
                        >
                            <Volume2 />
                            {active === 'sound' ? 'Playing…' : 'Play sound'}
                        </Button>
                    </CardFooter>
                </Card>
            </div>

            {result && (
                <Alert
                    role={result.failed ? 'alert' : 'status'}
                    variant={result.failed ? 'destructive' : 'default'}
                >
                    <AlertDescription>{result.message}</AlertDescription>
                </Alert>
            )}
        </main>
    );
}
