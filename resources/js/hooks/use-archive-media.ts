import { useEffect, useRef, useState } from 'react';

type Download = {
    controller: AbortController;
    promise: Promise<void>;
    media?: string;
    settled: boolean;
};

function release(download: Download) {
    download.controller.abort();
    if (download.media) {
        URL.revokeObjectURL(download.media);
    }
}

export function useArchiveMedia(
    urls: string[],
    attempt: number,
    prioritizeCurrent: boolean,
) {
    const requests = useRef(new Map<string, Download>());
    const [loaded, setLoaded] = useState<Record<string, string | null>>({});

    useEffect(() => {
        const pending = requests.current;
        return () => {
            for (const download of pending.values()) {
                release(download);
            }
            pending.clear();
        };
    }, []);

    useEffect(() => {
        const pending = requests.current;
        const wanted = new Map(urls.map((url) => [`${attempt}:${url}`, url]));
        for (const [key, download] of pending) {
            if (!wanted.has(key)) {
                release(download);
                pending.delete(key);
            }
        }

        function load(key: string, source: string) {
            const controller = new AbortController();
            const promise = fetch(source, { signal: controller.signal })
                .then((response) => {
                    if (
                        !response.ok ||
                        response.headers.get('Content-Type') !== 'video/mp4'
                    ) {
                        throw new Error('Recording unavailable');
                    }
                    return response.blob();
                })
                .then(
                    (blob) => {
                        download.settled = true;
                        if (!controller.signal.aborted) {
                            download.media = URL.createObjectURL(blob);
                            publish(download.media);
                        }
                    },
                    () => {
                        download.settled = true;
                        if (!controller.signal.aborted) {
                            publish(null);
                        }
                    },
                );
            const download: Download = { controller, promise, settled: false };
            pending.set(key, download);
            return promise;

            function publish(media: string | null) {
                const keys = [...pending.keys()];
                setLoaded((previous) => {
                    const active = Object.fromEntries(
                        keys.map((activeKey) => [
                            activeKey,
                            previous[activeKey],
                        ]),
                    );
                    return { ...active, [key]: media };
                });
            }
        }

        let active = true;
        const currentKey = wanted.keys().next().value;
        async function fillBuffer() {
            while (active) {
                const concurrency =
                    prioritizeCurrent &&
                    currentKey &&
                    !pending.get(currentKey)?.settled
                        ? 1
                        : 2;
                const inFlight = [...pending.values()]
                    .filter(({ settled }) => !settled)
                    .map(({ promise }) => promise);
                for (const [key, source] of wanted) {
                    if (inFlight.length >= concurrency) {
                        break;
                    }
                    if (!pending.has(key)) {
                        inFlight.push(load(key, source));
                    }
                }
                if (!inFlight.length) {
                    return;
                }
                await Promise.race(inFlight);
            }
        }
        void fillBuffer();

        return () => {
            active = false;
        };
    }, [urls, attempt, prioritizeCurrent]);

    return urls.map((url) => loaded[`${attempt}:${url}`]);
}
