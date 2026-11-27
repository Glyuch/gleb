import { useState } from 'react';
import type { ComponentProps } from 'react';
import { show } from '@/actions/App/Http/Controllers/LectureController';
import { institutionsPdf } from './institutions-scenes';
import type { InstitutionsScene } from './institutions-scenes';
import Poll from './poll';
import './institutions.css';

type Props = Omit<ComponentProps<typeof Poll>, 'question'> & {
    scene: InstitutionsScene;
    page: number;
    question?: ComponentProps<typeof Poll>['question'];
};

export default function InstitutionsSlide({
    scene,
    page,
    question,
    ...pollProps
}: Props) {
    const [previewVote, setPreviewVote] = useState(false);
    const voting =
        question &&
        (pollProps.clicker ? (pollProps.step ?? 0) > 0 : previewVote);
    const join =
        page === 1 && pollProps.clicker && !pollProps.room?.ended
            ? pollProps.room
            : null;

    if (voting && question) {
        return (
            <div className="institutions-vote">
                <div className="slide-heading">
                    <span className="eyebrow">Обсуждение</span>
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
        <div className="institutions-page">
            <h1 className="sr-only">{scene.title}</h1>
            <div className="institutions-projection">
                <img
                    className="institutions-original"
                    src={
                        '/media/institutions/' +
                        String(page).padStart(2, '0') +
                        '.svg'
                    }
                    alt={scene.subtitle ?? scene.title}
                />
                {join && (
                    <aside className="institutions-join">
                        <img
                            src={join.qrUrl}
                            alt="QR-код для участия в опросах"
                        />
                        <strong>{join.code}</strong>
                        <span>Голосование с телефона</span>
                    </aside>
                )}
            </div>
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
                <a
                    className="institutions-pdf"
                    href={institutionsPdf + '#page=' + page}
                    target="_blank"
                    rel="noreferrer"
                >
                    Открыть в PDF ↗
                </a>
            </div>
        </div>
    );
}
