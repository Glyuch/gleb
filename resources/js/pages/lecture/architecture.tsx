import {
    ArrowDown,
    ArrowRight,
    Landmark,
    Layers3,
    ShieldCheck,
    WalletCards,
} from 'lucide-react';
import { useState } from 'react';

import type { Scene } from './scenes';
import type { Room } from './types';
import './architecture.css';

export function ArchitectureCover({ room }: { room: Room | null }) {
    return (
        <div className="architecture-cover">
            <div>
                <span className="eyebrow">Глеб Юченков · Темы 1 и 2</span>
                <h1>
                    Архитектура и<br />
                    инфраструктура
                    <br />
                    <em>финансового рынка</em>
                </h1>
                <p>
                    Кто устанавливает правила и что происходит после нажатия
                    «Купить»
                </p>
                <div className="cover-meta">
                    <span>2 части по 60 мин</span>
                    <span>Опросы с телефона</span>
                </div>
            </div>
            <div className="architecture-cover-map">
                {[
                    {
                        Icon: WalletCards,
                        label: 'Клиент',
                        detail: 'Даёт поручение',
                    },
                    {
                        Icon: Layers3,
                        label: 'Рынок',
                        detail: 'Заключает и исполняет сделку',
                    },
                    {
                        Icon: ShieldCheck,
                        label: 'Правила',
                        detail: 'Распределяют права и риски',
                    },
                ].map(({ Icon, label, detail }) => (
                    <div className="architecture-cover-node" key={label}>
                        <Icon size={38} />
                        <div>
                            <b>{label}</b>
                            <span>{detail}</span>
                        </div>
                    </div>
                ))}
                {room && !room.ended && (
                    <div className="cover-join">
                        <img
                            src={room.qrUrl}
                            alt="QR-код подключения к лекции"
                        />
                        <div>
                            <b>Подключайтесь к опросам</b>
                            <span>Один QR на всё занятие</span>
                            <strong>{room.code}</strong>
                        </div>
                    </div>
                )}
            </div>
        </div>
    );
}

export function ArchitectureCards({
    cards,
}: {
    cards: NonNullable<Scene['cards']>;
}) {
    return (
        <div className={'architecture-cards cards-' + cards.length}>
            {cards.map(([title, detail]) => (
                <article key={title}>
                    <h2>{title}</h2>
                    <p>{detail}</p>
                </article>
            ))}
        </div>
    );
}

type InteractiveProps = {
    presentationStep?: number;
    onPresentationStepChange?: (step: number) => void;
};

export function ArchitectureSequence({
    cards,
    presentationStep,
    onPresentationStepChange,
}: InteractiveProps & { cards: NonNullable<Scene['cards']> }) {
    const [localStep, setLocalStep] = useState(0);
    const step = presentationStep ?? localStep;
    const select = onPresentationStepChange ?? setLocalStep;

    return (
        <div className="architecture-sequence">
            <ol>
                {cards.map(([label], index) => (
                    <li key={label}>
                        <button
                            aria-current={index === step ? 'step' : undefined}
                            onClick={() => select(index)}
                        >
                            <span>{index + 1}</span>
                            {label}
                            {index === step && <ArrowRight size={27} />}
                        </button>
                    </li>
                ))}
            </ol>
            <article className="architecture-step-detail" aria-live="polite">
                <span className="eyebrow">
                    Шаг {step + 1} из {cards.length}
                </span>
                <h2>{cards[step][0]}</h2>
                <p>{cards[step][1]}</p>
            </article>
        </div>
    );
}

export function ArchitectureNetting({
    presentationStep,
    onPresentationStepChange,
}: InteractiveProps) {
    const [localStep, setLocalStep] = useState(0);
    const step = presentationStep ?? localStep;
    const select = onPresentationStepChange ?? setLocalStep;

    return (
        <div className="architecture-netting">
            <div className="architecture-tabs" aria-label="Способ расчёта">
                <button aria-pressed={step === 0} onClick={() => select(0)}>
                    Отдельно по каждой сделке
                </button>
                <button aria-pressed={step === 1} onClick={() => select(1)}>
                    После взаимозачёта
                </button>
            </div>
            <div className="architecture-payment" aria-live="polite">
                <b>А</b>
                <div>
                    <span>{step === 0 ? '10 млн ₽' : '4 млн ₽'}</span>
                    <ArrowRight aria-label="А платит Б" />
                    {step === 0 && (
                        <>
                            <ArrowRight
                                className="back-flow"
                                aria-label="Б платит А"
                            />
                            <span>6 млн ₽</span>
                        </>
                    )}
                </div>
                <b>Б</b>
            </div>
            <div className="architecture-netting-result">
                <ArrowDown size={26} />
                <span>Общий объём платежей</span>
                <strong>{step === 0 ? '16 млн ₽' : '4 млн ₽'}</strong>
            </div>
        </div>
    );
}

export function ArchitectureComparison() {
    return (
        <table className="architecture-comparison">
            <thead>
                <tr>
                    <th scope="col">Функция</th>
                    <th scope="col">Россия</th>
                    <th scope="col">США</th>
                </tr>
            </thead>
            <tbody>
                <tr>
                    <th scope="row">Торги акциями</th>
                    <td>Московская биржа</td>
                    <td>NYSE, Nasdaq и другие площадки</td>
                </tr>
                <tr>
                    <th scope="row">Клиринг и ЦК</th>
                    <td>НКЦ</td>
                    <td>NSCC (группа DTCC)</td>
                </tr>
                <tr>
                    <th scope="row">
                        Централизованный учёт и расчёты по бумагам
                    </th>
                    <td>НРД</td>
                    <td>DTC (группа DTCC)</td>
                </tr>
                <tr>
                    <th scope="row">Мгновенные межбанковские платежи</th>
                    <td>СБП Банка России</td>
                    <td>FedNow Федеральной резервной системы</td>
                </tr>
            </tbody>
        </table>
    );
}

export function ArchitectureFinish({
    cards,
    onSources,
}: {
    cards: NonNullable<Scene['cards']>;
    onSources: () => void;
}) {
    return (
        <div className="architecture-finish">
            <ArchitectureCards cards={cards} />
            <button className="primary-button" onClick={onSources}>
                <Landmark size={24} />
                Материалы и источники
            </button>
        </div>
    );
}
