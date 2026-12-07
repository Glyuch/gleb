import {
    ArrowDown,
    ArrowLeftRight,
    ArrowRight,
    ArrowUpDown,
} from 'lucide-react';

type Participant = readonly [name: string, role: string];

const shopper = ['Покупатель', 'Держатель карты'] as const;
const shop = ['Магазин', 'Касса и терминал'] as const;
const acquirer = [
    'Эквайер',
    'Подключает магазин и принимает операции',
] as const;
const network = ['Платёжная сеть', 'Например, «Мир». Оператор — НСПК'] as const;
const issuer = ['Эмитент', 'Выпустил карту покупателя'] as const;

export const cardPaymentStages = [
    {
        label: 'Авторизация',
        signal: 'Сообщения в обе стороны',
        kind: 'message',
        nodes: [shopper, shop, acquirer, network, issuer],
        detail: 'Терминал передаёт сумму и данные операции. Эмитент проверяет карту, доступный остаток или лимит и риск мошенничества. Ответ возвращается через сеть и эквайера на терминал.',
        outcome:
            'При одобрении эмитент обычно резервирует 60 000 ₽. Магазин видит «Одобрено».',
    },
    {
        label: 'Клиринг',
        signal: 'Данные подтверждённых операций',
        kind: 'message',
        nodes: [
            shop,
            acquirer,
            ['Клиринговый центр', 'Обрабатывает операции по правилам системы'],
            issuer,
        ],
        detail: 'Магазин подтверждает операцию к списанию (capture). Эквайер направляет данные в клиринг. Эмитент получает данные операции для окончательного отражения суммы у покупателя.',
        outcome:
            'Клиринг определяет, сколько должен каждый участник, с учётом возвратов и межбанковских комиссий.',
    },
    {
        label: 'Расчёт между банками',
        signal: 'Деньги на счетах банков',
        kind: 'money',
        nodes: [
            issuer,
            ['Расчётный центр', 'Исполняет обязательства по счетам банков'],
            acquirer,
        ],
        detail: 'Расчётный центр получает итог клиринга и исполняет списания и зачисления по счетам участников.',
        outcome:
            'Покупка обычно входит в общую расчётную позицию банка вместе с другими операциями.',
    },
    {
        label: 'Выплата магазину',
        signal: 'Деньги на счёте магазина',
        kind: 'money',
        nodes: [
            ['Эквайер', 'Формирует выплату и реестр операций'],
            ['Счёт магазина', 'Зачисление видно по выписке'],
        ],
        detail: 'Эквайер перечисляет выручку в срок по договору. Если комиссия удерживается при выплате, магазин получает сумму покупки за вычетом комиссии эквайринга.',
        outcome:
            'Магазин сверяет выплату с реестром операций. В одной выплате может быть несколько покупок.',
    },
] as const;

const interbankParticipants = [
    ['Плательщик', 'Счёт в банке А'],
    ['Банк А', 'Банк плательщика'],
    ['Банк России', 'Корсчета обоих банков'],
    ['Банк Б', 'Банк получателя'],
    ['Поставщик', 'Счёт в банке Б'],
] as const;

export const interbankPaymentStages = [
    {
        label: 'Поручение',
        signal: 'Сообщение от клиента',
        kind: 'message',
        nodes: [0, 1],
        edges: [0],
        detail: 'Плательщик указывает сумму, счёт поставщика, БИК банка и назначение платежа. Банк А проверяет подпись, реквизиты и доступный остаток.',
    },
    {
        label: 'Отправка',
        signal: 'Межбанковское распоряжение',
        kind: 'message',
        nodes: [1, 2],
        edges: [1],
        detail: 'Банк А списывает 60 000 ₽ со счёта клиента и отправляет распоряжение в платёжную систему Банка России. Теперь для расчёта нужна ликвидность самого банка А.',
    },
    {
        label: 'Расчёт в Банке России',
        signal: 'Деньги на корсчетах',
        kind: 'money',
        nodes: [2],
        edges: [],
        detail: 'Банк России проверяет доступную ликвидность банка А. При исполнении 60 000 ₽ списываются с корсчёта банка А и зачисляются на корсчёт банка Б. При нехватке ликвидности возможна очередь.',
    },
    {
        label: 'Зачисление',
        signal: 'Извещение и деньги на счёте получателя',
        kind: 'money',
        nodes: [2, 3, 4],
        edges: [2, 3],
        detail: 'Банк Б получает сведения об исполненном платеже и зачисляет 60 000 ₽ на счёт поставщика. Поставщик видит поступление в выписке.',
    },
] as const;

const accountEntries = [
    ['Счёт плательщика в А', '−60 000 ₽', 1],
    ['Корсчёт банка А в ЦБ', '−60 000 ₽', 2],
    ['Корсчёт банка Б в ЦБ', '+60 000 ₽', 2],
    ['Счёт поставщика в Б', '+60 000 ₽', 3],
] as const;

function PaymentChain({
    participants,
    activeNodes,
    activeEdges,
    bothWays = false,
    messageEdge,
}: {
    participants: readonly Participant[];
    activeNodes?: readonly number[];
    activeEdges?: readonly number[];
    bothWays?: boolean;
    messageEdge?: number;
}) {
    const HorizontalArrow = bothWays ? ArrowLeftRight : ArrowRight;
    const VerticalArrow = bothWays ? ArrowUpDown : ArrowDown;

    return (
        <ol className="eco-chain" role="list">
            {participants.map(([name, role], index) => (
                <li
                    key={name}
                    data-active={activeNodes?.includes(index) ?? true}
                >
                    <div className="eco-chain-node">
                        <strong>{name}</strong>
                        <span>{role}</span>
                    </div>
                    {index < participants.length - 1 && (
                        <span
                            className="eco-chain-arrow"
                            data-active={activeEdges?.includes(index) ?? true}
                            data-message={messageEdge === index}
                            aria-hidden="true"
                        >
                            <HorizontalArrow className="eco-chain-horizontal" />
                            <VerticalArrow className="eco-chain-vertical" />
                        </span>
                    )}
                </li>
            ))}
        </ol>
    );
}

export function CardPayment({ step }: { step: number }) {
    const stage = cardPaymentStages[step];

    return (
        <section className="eco-flow" data-kind={stage.kind}>
            <h2>{stage.signal}</h2>
            <PaymentChain
                participants={stage.nodes}
                bothWays={stage.kind === 'message' && step === 0}
            />
            <p>{stage.detail}</p>
            <p className="eco-flow-outcome">{stage.outcome}</p>
        </section>
    );
}

export function InterbankPayment({ step }: { step: number }) {
    const stage = interbankPaymentStages[step];

    return (
        <section className="eco-flow" data-kind={stage.kind}>
            <h2>{stage.signal}</h2>
            <PaymentChain
                participants={interbankParticipants}
                activeNodes={stage.nodes}
                activeEdges={stage.edges}
                messageEdge={step === 3 ? 2 : undefined}
            />
            <p>{stage.detail}</p>
            <dl
                className="eco-account-entries"
                aria-label="Изменения остатков на счетах"
            >
                {accountEntries.map(([account, amount, recordedAt]) => (
                    <div key={account} data-current={step === recordedAt}>
                        <dt>{account}</dt>
                        <dd>{step >= recordedAt ? amount : 'Ожидает'}</dd>
                    </div>
                ))}
            </dl>
        </section>
    );
}
