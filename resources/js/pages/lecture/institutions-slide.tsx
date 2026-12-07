import { useEffect, useRef, useState } from 'react';
import type { ComponentProps, ReactNode } from 'react';
import { show } from '@/actions/App/Http/Controllers/LectureController';
import Poll from './poll';
import type { WebScene } from './web-scene';
import './institutions.css';

type Props = Omit<ComponentProps<typeof Poll>, 'question'> & {
    scene: WebScene;
    duration?: number;
    interaction?: ReactNode;
    question?: ComponentProps<typeof Poll>['question'];
};

function SlideBody({
    body,
}: {
    body: Exclude<WebScene['body'], { layout: 'interactive' }>;
}) {
    if (body.layout === 'route') {
        return (
            <div className="institutions-route">
                {body.groups.map(({ title, points }) => (
                    <section key={title} className="institutions-route-group">
                        <h2>{title}</h2>
                        <ol role="list">
                            {points.map(([name, text]) => (
                                <li key={name}>
                                    <h3>{name}</h3>
                                    <p>{text}</p>
                                </li>
                            ))}
                        </ol>
                    </section>
                ))}
            </div>
        );
    }

    return (
        <dl
            className="institutions-points"
            data-columns={
                body.points.length === 2 || body.points.length === 4 ? 2 : 3
            }
        >
            {body.points.map(([title, text]) => (
                <div key={title}>
                    <dt>{title}</dt>
                    <dd>{text}</dd>
                </div>
            ))}
        </dl>
    );
}

export default function InstitutionsSlide({
    scene,
    question,
    duration = 60,
    interaction,
    ...pollProps
}: Props) {
    const [previewVote, setPreviewVote] = useState(false);
    const content = useRef<HTMLDivElement>(null);
    const voting = Boolean(
        question &&
        !pollProps.room?.ended &&
        (pollProps.clicker ? (pollProps.step ?? 0) > 0 : previewVote),
    );
    const cover = scene.body.layout === 'cover';
    const join =
        cover && pollProps.clicker && !pollProps.room?.ended
            ? pollProps.room
            : null;

    useEffect(() => {
        content.current?.closest('.institutions-shell')?.scrollTo({ top: 0 });
    }, [voting]);

    if (voting && question) {
        return (
            <div className="institutions-vote" ref={content}>
                <div className="slide-heading">
                    <h1>{question.text}</h1>
                    {!pollProps.clicker && (
                        <button onClick={() => setPreviewVote(false)}>
                            Вернуться к слайду
                        </button>
                    )}
                </div>
                <Poll {...pollProps} question={question} />
            </div>
        );
    }

    return (
        <div
            className="institutions-page"
            data-layout={scene.body.layout}
            ref={content}
        >
            <div className="institutions-main">
                <header className="institutions-heading">
                    {cover && (
                        <p className="institutions-credit">
                            Глеб Юченков · {duration} минут
                        </p>
                    )}
                    <h1>{scene.title}</h1>
                    {scene.subtitle && (
                        <p className="institutions-intro">{scene.subtitle}</p>
                    )}
                </header>
                {scene.body.layout === 'interactive' ? (
                    interaction
                ) : (
                    <SlideBody body={scene.body} />
                )}
            </div>
            {scene.breakAfter && (
                <p className="institutions-prompt">
                    После практикума · перерыв {scene.breakAfter} минут
                </p>
            )}
            {scene.prompt && (
                <p className="institutions-prompt">{scene.prompt}</p>
            )}
            {join && (
                <aside className="institutions-join">
                    <img src={join.qrUrl} alt="QR-код для участия в опросах" />
                    <div>
                        <a href={join.joinUrl}>Голосование с телефона</a>
                        <strong>{join.code}</strong>
                    </div>
                </aside>
            )}
            {(scene.recap || (question && !pollProps.clicker)) && (
                <div className="institutions-links">
                    {scene.recap && (
                        <a
                            href={
                                show.url({ deck: 'architecture' }) +
                                '#slide-' +
                                scene.recap.slide
                            }
                            target="_blank"
                            rel="noreferrer"
                        >
                            Из первой части · {scene.recap.label} ↗
                        </a>
                    )}
                    {question && !pollProps.clicker && (
                        <button onClick={() => setPreviewVote(true)}>
                            Обсудить с залом
                        </button>
                    )}
                </div>
            )}
        </div>
    );
}
