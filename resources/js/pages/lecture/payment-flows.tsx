import { useId } from 'react';

export const cardPaymentStages = [
    {
        label: 'Авторизация',
        signal: 'Сообщения в обе стороны',
        detail: 'Терминал передаёт сумму и данные операции. Эмитент проверяет карту, доступный остаток или лимит и риск мошенничества. Ответ возвращается через сеть и эквайера на терминал.',
        outcome:
            'При одобрении эмитент обычно резервирует 60 000 ₽. Магазин видит «Одобрено».',
    },
    {
        label: 'Клиринг',
        signal: 'Данные подтверждённых операций',
        detail: 'Магазин подтверждает операцию к списанию (capture). Эквайер направляет данные в клиринг. Эмитент получает данные операции для окончательного отражения суммы у покупателя.',
        outcome:
            'Клиринг определяет, сколько должен каждый участник, с учётом возвратов и межбанковских комиссий.',
    },
    {
        label: 'Расчёт между банками',
        signal: 'Деньги на счетах банков',
        detail: 'Расчётный центр получает итог клиринга и исполняет списания и зачисления по счетам участников.',
        outcome:
            'Покупка обычно входит в общую расчётную позицию банка вместе с другими операциями.',
    },
    {
        label: 'Выплата магазину',
        signal: 'Деньги на счёте магазина',
        detail: 'Эквайер перечисляет выручку в срок по договору. Если комиссия удерживается при выплате, магазин получает сумму покупки за вычетом комиссии эквайринга.',
        outcome:
            'Магазин сверяет выплату с реестром операций. В одной выплате может быть несколько покупок.',
    },
] as const;

export const interbankPaymentStages = [
    {
        label: 'Поручение',
        signal: 'Сообщение от клиента',
        detail: 'Плательщик указывает сумму, счёт поставщика, БИК банка и назначение платежа. Банк А проверяет подпись, реквизиты и доступный остаток.',
    },
    {
        label: 'Отправка',
        signal: 'Межбанковское распоряжение',
        detail: 'Банк А списывает 60 000 ₽ со счёта клиента и отправляет распоряжение в платёжную систему Банка России. Теперь для расчёта нужна ликвидность самого банка А.',
    },
    {
        label: 'Расчёт в Банке России',
        signal: 'Деньги на корсчетах',
        detail: 'Банк России проверяет доступную ликвидность банка А. При исполнении 60 000 ₽ списываются с корсчёта банка А и зачисляются на корсчёт банка Б. При нехватке ликвидности возможна очередь.',
    },
    {
        label: 'Зачисление',
        signal: 'Извещение и деньги на счёте получателя',
        detail: 'Банк Б получает сведения об исполненном платеже и зачисляет 60 000 ₽ на счёт поставщика. Поставщик видит поступление в выписке.',
    },
] as const;

const mapWidth = 1200;
const mapHeight = 490;

type MapNode = {
    id: string;
    title: string;
    detail: string;
    x: number;
    y: number;
    stages: readonly number[];
    width?: number;
    account?: boolean;
};

type MapRoute = {
    id: string;
    path: string;
    label: string;
    x: number;
    y: number;
    stage: number;
    kind: 'message' | 'money';
    twoWay?: boolean;
};

const cardNodes: MapNode[] = [
    {
        id: 'shopper',
        title: 'Покупатель',
        detail: 'Держатель карты',
        x: 124,
        y: 82,
        stages: [0],
    },
    {
        id: 'shop',
        title: 'Магазин',
        detail: 'Касса и терминал',
        x: 425,
        y: 82,
        stages: [0, 1],
    },
    {
        id: 'network',
        title: 'Платёжная сеть',
        detail: '«Мир» · оператор НСПК',
        x: 785,
        y: 82,
        stages: [0],
    },
    {
        id: 'acquirer',
        title: 'Эквайер',
        detail: 'Обслуживает магазин',
        x: 425,
        y: 260,
        stages: [0, 1, 2, 3],
    },
    {
        id: 'clearing',
        title: 'Клиринговый центр',
        detail: 'Определяет обязательства',
        x: 785,
        y: 260,
        width: 220,
        stages: [1],
    },
    {
        id: 'issuer',
        title: 'Эмитент',
        detail: 'Выпустил карту',
        x: 1068,
        y: 260,
        stages: [0, 1, 2],
    },
    {
        id: 'settlement',
        title: 'Расчётный центр',
        detail: 'Исполняет обязательства',
        x: 785,
        y: 425,
        width: 220,
        stages: [2],
    },
    {
        id: 'merchant-account',
        title: 'Счёт магазина',
        detail: 'Поступление выручки',
        x: 124,
        y: 425,
        stages: [3],
    },
];

const cardRoutes: MapRoute[] = [
    {
        id: 'tap',
        path: 'M 226 82 H 321',
        label: 'Карта',
        x: 274,
        y: 65,
        stage: 0,
        kind: 'message',
    },
    {
        id: 'terminal',
        path: 'M 390 129 V 212',
        label: 'Запрос / ответ',
        x: 310,
        y: 173,
        stage: 0,
        kind: 'message',
        twoWay: true,
    },
    {
        id: 'auth-network',
        path: 'M 520 230 C 587 230 616 82 681 82',
        label: 'Авторизация',
        x: 583,
        y: 135,
        stage: 0,
        kind: 'message',
        twoWay: true,
    },
    {
        id: 'auth-issuer',
        path: 'M 889 82 C 1000 82 1068 130 1068 211',
        label: 'Решение эмитента',
        x: 1020,
        y: 74,
        stage: 0,
        kind: 'message',
        twoWay: true,
    },
    {
        id: 'capture',
        path: 'M 461 125 V 214',
        label: 'К списанию',
        x: 520,
        y: 173,
        stage: 1,
        kind: 'message',
    },
    {
        id: 'clearing-file',
        path: 'M 527 266 H 670',
        label: 'Данные операций',
        x: 600,
        y: 251,
        stage: 1,
        kind: 'message',
    },
    {
        id: 'clearing-issuer',
        path: 'M 899 266 H 962',
        label: 'Реестр',
        x: 931,
        y: 251,
        stage: 1,
        kind: 'message',
    },
    {
        id: 'positions',
        path: 'M 785 306 V 378',
        label: 'Позиции банков',
        x: 875,
        y: 346,
        stage: 1,
        kind: 'message',
    },
    {
        id: 'issuer-settlement',
        path: 'M 1068 306 C 1068 393 995 425 901 425',
        label: 'Списание',
        x: 1031,
        y: 413,
        stage: 2,
        kind: 'money',
    },
    {
        id: 'settlement-acquirer',
        path: 'M 669 425 H 561 Q 425 425 425 307',
        label: 'Зачисление',
        x: 564,
        y: 407,
        stage: 2,
        kind: 'money',
    },
    {
        id: 'payout',
        path: 'M 322 270 H 221 Q 124 270 124 378',
        label: 'Выплата выручки',
        x: 202,
        y: 254,
        stage: 3,
        kind: 'money',
    },
];

const interbankNodes: MapNode[] = [
    {
        id: 'payer',
        title: 'Плательщик',
        detail: 'Даёт поручение',
        x: 103,
        y: 98,
        width: 174,
        stages: [0],
    },
    {
        id: 'bank-a',
        title: 'Банк А',
        detail: 'Банк плательщика',
        x: 350,
        y: 98,
        width: 174,
        stages: [0, 1],
    },
    {
        id: 'central-bank',
        title: 'Банк России',
        detail: 'Платёжная система',
        x: 600,
        y: 98,
        width: 184,
        stages: [1, 2, 3],
    },
    {
        id: 'bank-b',
        title: 'Банк Б',
        detail: 'Банк получателя',
        x: 850,
        y: 98,
        width: 174,
        stages: [3],
    },
    {
        id: 'supplier',
        title: 'Поставщик',
        detail: 'Получает оплату',
        x: 1097,
        y: 98,
        width: 174,
        stages: [3],
    },
    {
        id: 'payer-account',
        title: 'Счёт плательщика',
        detail: '−60 000 ₽',
        x: 127,
        y: 398,
        width: 216,
        stages: [1],
        account: true,
    },
    {
        id: 'bank-a-account',
        title: 'Корсчёт банка А',
        detail: '−60 000 ₽',
        x: 443,
        y: 325,
        stages: [2],
        account: true,
    },
    {
        id: 'bank-b-account',
        title: 'Корсчёт банка Б',
        detail: '+60 000 ₽',
        x: 757,
        y: 325,
        stages: [2],
        account: true,
    },
    {
        id: 'supplier-account',
        title: 'Счёт поставщика',
        detail: '+60 000 ₽',
        x: 1073,
        y: 398,
        width: 216,
        stages: [3],
        account: true,
    },
];

const interbankRoutes: MapRoute[] = [
    {
        id: 'client-order',
        path: 'M 194 98 H 257',
        label: 'Поручение',
        x: 225,
        y: 43,
        stage: 0,
        kind: 'message',
    },
    {
        id: 'bank-order',
        path: 'M 441 98 H 502',
        label: 'Распоряжение',
        x: 471,
        y: 43,
        stage: 1,
        kind: 'message',
    },
    {
        id: 'settlement-notice',
        path: 'M 696 98 H 757',
        label: 'Извещение',
        x: 726,
        y: 43,
        stage: 3,
        kind: 'message',
    },
    {
        id: 'statement',
        path: 'M 941 98 H 1005',
        label: 'Выписка',
        x: 974,
        y: 43,
        stage: 3,
        kind: 'message',
    },
    {
        id: 'client-debit',
        path: 'M 242 398 Q 300 398 300 296 V 145',
        label: 'Списание',
        x: 249,
        y: 273,
        stage: 1,
        kind: 'money',
    },
    {
        id: 'central-settlement',
        path: 'M 547 325 H 651',
        label: '60 000 ₽',
        x: 598,
        y: 307,
        stage: 2,
        kind: 'money',
    },
    {
        id: 'client-credit',
        path: 'M 900 145 V 296 Q 900 398 958 398',
        label: 'Зачисление',
        x: 960,
        y: 273,
        stage: 3,
        kind: 'money',
    },
];

function PaymentMap({
    title,
    nodes,
    routes,
    step,
    stage,
    centralBankAccounts = false,
}: {
    title: string;
    nodes: readonly MapNode[];
    routes: readonly MapRoute[];
    step: number;
    stage: { signal: string; detail: string; outcome?: string };
    centralBankAccounts?: boolean;
}) {
    const marker = useId();
    const messages = `${marker}-message`;
    const money = `${marker}-money`;

    return (
        <section className="payment-map" aria-label={title}>
            <div className="payment-map-body">
                <div
                    className="payment-map-scroll"
                    role="region"
                    aria-label={title}
                    tabIndex={0}
                >
                    <div className="payment-map-board">
                        <svg
                            className="payment-map-routes"
                            viewBox={`0 0 ${mapWidth} ${mapHeight}`}
                            role="img"
                            aria-label="Пунктирные стрелки показывают сообщения, сплошные — расчёты и операции по счетам"
                        >
                            <defs>
                                <marker
                                    id={messages}
                                    viewBox="0 0 10 10"
                                    refX="8"
                                    refY="5"
                                    markerWidth="5"
                                    markerHeight="5"
                                    orient="auto-start-reverse"
                                >
                                    <path
                                        d="M 0 0 L 9 5 L 0 10 Z"
                                        className="payment-arrow-message"
                                    />
                                </marker>
                                <marker
                                    id={money}
                                    viewBox="0 0 10 10"
                                    refX="8"
                                    refY="5"
                                    markerWidth="5"
                                    markerHeight="5"
                                    orient="auto"
                                >
                                    <path
                                        d="M 0 0 L 9 5 L 0 10 Z"
                                        className="payment-arrow-money"
                                    />
                                </marker>
                            </defs>
                            {centralBankAccounts && (
                                <g
                                    className="payment-map-zone"
                                    data-active={step === 2}
                                >
                                    <path d="M 600 145 V 216" />
                                    <rect
                                        x="320"
                                        y="216"
                                        width="560"
                                        height="175"
                                        rx="18"
                                    />
                                    <text x="600" y="249">
                                        Счета банков в Банке России
                                    </text>
                                </g>
                            )}
                            {routes.map(
                                ({
                                    id,
                                    path,
                                    label,
                                    x,
                                    y,
                                    stage: routeStep,
                                    kind,
                                    twoWay,
                                }) => {
                                    const arrowhead = `url(#${kind === 'message' ? messages : money})`;

                                    return (
                                        <g
                                            key={id}
                                            data-route={id}
                                            data-kind={kind}
                                            data-active={step === routeStep}
                                        >
                                            <path
                                                d={path}
                                                markerStart={
                                                    twoWay
                                                        ? arrowhead
                                                        : undefined
                                                }
                                                markerEnd={arrowhead}
                                            />
                                            <text x={x} y={y}>
                                                {label}
                                            </text>
                                        </g>
                                    );
                                },
                            )}
                        </svg>
                        <ul className="payment-map-nodes" role="list">
                            {nodes.map(
                                ({
                                    id,
                                    title,
                                    detail,
                                    x,
                                    y,
                                    stages,
                                    width = 196,
                                    account = false,
                                }) => (
                                    <li
                                        key={id}
                                        data-node={id}
                                        data-active={stages.includes(step)}
                                        data-account={account}
                                        data-posted={
                                            account && step >= stages[0]
                                        }
                                        style={{
                                            left: `${(x / mapWidth) * 100}%`,
                                            top: `${(y / mapHeight) * 100}%`,
                                            width: `${(width / mapWidth) * 100}%`,
                                        }}
                                    >
                                        <strong>{title}</strong>
                                        <span>{detail}</span>
                                    </li>
                                ),
                            )}
                        </ul>
                    </div>
                </div>
                <aside className="payment-map-detail">
                    <div className="payment-map-legend">
                        <span data-kind="message">Сообщения и данные</span>
                        <span data-kind="money">
                            Расчёты и записи по счетам
                        </span>
                    </div>
                    <h2>{stage.signal}</h2>
                    <p>{stage.detail}</p>
                    {stage.outcome && (
                        <p className="payment-map-outcome">{stage.outcome}</p>
                    )}
                </aside>
            </div>
        </section>
    );
}

export function CardPayment({ step }: { step: number }) {
    return (
        <PaymentMap
            title="Карта карточного платежа"
            nodes={cardNodes}
            routes={cardRoutes}
            step={step}
            stage={cardPaymentStages[step]}
        />
    );
}

export function InterbankPayment({ step }: { step: number }) {
    return (
        <PaymentMap
            title="Карта межбанковского платежа"
            nodes={interbankNodes}
            routes={interbankRoutes}
            step={step}
            stage={interbankPaymentStages[step]}
            centralBankAccounts
        />
    );
}
