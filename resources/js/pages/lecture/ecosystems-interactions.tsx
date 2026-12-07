import { useState } from 'react';
import {
    budgetScenario,
    creditScenario,
    insuranceScenario,
} from './ecosystems-finance';
import { rubles } from './finance';
import {
    CardPayment,
    InterbankPayment,
    cardPaymentStages,
    interbankPaymentStages,
} from './payment-flows';
import type { InteractionModel } from './web-scene';
import './ecosystems.css';

type InteractionProps = {
    model: InteractionModel;
    presentationStep?: number;
    onPresentationStepChange?: (step: number) => void;
};

const paymentStages = [
    {
        label: 'Поручение',
        from: 'Покупатель',
        to: 'Платёжный провайдер',
        action: 'Поручение на 60 000 ₽',
        detail: 'Покупатель проверяет сумму и подтверждает операцию. Провайдер принимает поручение.',
    },
    {
        label: 'Передача',
        from: 'Провайдер плательщика',
        to: 'Участники маршрута',
        action: 'Платёжные сообщения',
        detail: 'Участники передают реквизиты и статус операции по правилам выбранного маршрута.',
    },
    {
        label: 'Клиринг',
        from: 'Данные операций',
        to: 'Клиринговый центр',
        action: 'Обязательства по расчёту',
        detail: 'В схемах с отдельным клирингом определяют, кто, кому и сколько должен исполнить.',
    },
    {
        label: 'Расчёт и зачисление',
        from: 'Счета участников',
        to: 'Счёт продавца',
        action: 'Исполнение и подтверждение',
        detail: 'Расчёт исполняет обязательства между участниками. Продавец проверяет зачисление по выписке.',
    },
] as const;

const creditStages = [
    {
        label: 'Исходная заявка',
        rate: 18,
        weight: 100,
        cap: 30,
        detail: 'Сумма 60 000 ₽, срок 12 месяцев, доход 60 000 ₽ и другие платежи по долгам 25 000 ₽ в месяц.',
    },
    {
        label: 'Ставка выше',
        rate: 30,
        weight: 100,
        cap: 30,
        detail: 'Меняется ставка нового кредита. Сравните ежемесячный платёж и ПДН при той же сумме и сроке.',
    },
    {
        label: 'Надбавка к риску',
        rate: 30,
        weight: 150,
        cap: 30,
        detail: 'Тот же кредит сильнее увеличивает активы, взвешенные по риску. Запас капитала относительно внутренней цели уменьшается.',
    },
    {
        label: 'Лимит портфеля ниже',
        rate: 30,
        weight: 150,
        cap: 20,
        detail: 'При текущей доле рискованных кредитов банк может добавить в эту категорию 25 000 ₽. Заявка на 60 000 ₽ превышает остаток лимита.',
    },
] as const;

const budgetStages = [
    { label: 'По графику', extra: 0, reserve: 0 },
    { label: 'Внеплановый расход', extra: 8_000, reserve: 0 },
    { label: 'Используем резерв', extra: 8_000, reserve: 5_000 },
] as const;

const insuranceStages = [
    { label: 'Исходный портфель', losses: 64 },
    { label: 'Убытки выросли', losses: 76 },
] as const;

const stages = {
    payment: paymentStages,
    'card-payment': cardPaymentStages,
    'interbank-payment': interbankPaymentStages,
    credit: creditStages,
    budget: budgetStages,
    insurance: insuranceStages,
};

const percentage = (value: number) =>
    new Intl.NumberFormat('ru-RU', {
        style: 'percent',
        maximumFractionDigits: 1,
    }).format(value / 100);

function Payment({ step }: { step: number }) {
    const { from, to, action, detail } = paymentStages[step];

    return (
        <div className="eco-payment">
            <div className="eco-payment-route">
                <strong>{from}</strong>
                <span>
                    {action} <b aria-hidden="true">→</b>
                </span>
                <strong>{to}</strong>
            </div>
            <p>{detail}</p>
        </div>
    );
}

function Credit({ step }: { step: number }) {
    const { rate, weight, cap, detail } = creditStages[step];
    const result = creditScenario(rate, weight, cap);

    return (
        <>
            <div className="eco-credit">
                <section>
                    <h2>Заёмщик</h2>
                    <dl>
                        <div>
                            <dt>Ставка по новому кредиту</dt>
                            <dd>{percentage(rate)}</dd>
                        </div>
                        <div>
                            <dt>Платёж по новому кредиту</dt>
                            <dd>{rubles(result.monthlyPayment)}</dd>
                        </div>
                        <div>
                            <dt>Долговая нагрузка · ПДН</dt>
                            <dd>{percentage(result.debtBurden)}</dd>
                        </div>
                    </dl>
                </section>
                <section>
                    <h2>Банк</h2>
                    <dl>
                        <div>
                            <dt>Вес риска по заявке</dt>
                            <dd>{percentage(weight)}</dd>
                        </div>
                        <div>
                            <dt>Запас капитала после выдачи</dt>
                            <dd data-loss={result.capitalHeadroom < 0}>
                                {rubles(result.capitalHeadroom)}
                            </dd>
                        </div>
                        <div>
                            <dt>
                                Доля рискованных выдач после кредита · лимит
                            </dt>
                            <dd data-loss={result.shareAfterLoan > cap}>
                                {percentage(result.shareAfterLoan)} ·{' '}
                                {percentage(cap)}
                            </dd>
                        </div>
                        <div>
                            <dt>Доступно новых выдач в этой категории</dt>
                            <dd>{rubles(result.availableIssuance)}</dd>
                        </div>
                    </dl>
                </section>
            </div>
            <p>{detail}</p>
            <p className="eco-fine">
                Учебные параметры. Ставка номинальная. ПСК включает проценты и
                расходы, учитываемые по 353-ФЗ. Расчёт платежа аннуитетный. Цель
                по капиталу 10%, до заявки портфель выдач 1 млн ₽, в том числе
                180 тыс. ₽ в рискованной категории.
            </p>
        </>
    );
}

function Budget({ step }: { step: number }) {
    const { extra, reserve } = budgetStages[step];
    const { available, scheduled, remainder } = budgetScenario(extra, reserve);

    return (
        <>
            <table className="eco-ledger">
                <thead>
                    <tr>
                        <th scope="col">Дата</th>
                        <th scope="col">Операция в первом месяце</th>
                        <th scope="col">Сумма</th>
                    </tr>
                </thead>
                <tbody>
                    <tr>
                        <td>5-е</td>
                        <th scope="row">Свободно после регулярных расходов</th>
                        <td>{rubles(available)}</td>
                    </tr>
                    <tr>
                        <td>12-е</td>
                        <th scope="row">Внеплановый расход</th>
                        <td>{extra ? rubles(-extra) : rubles(0)}</td>
                    </tr>
                    <tr>
                        <td>19-е</td>
                        <th scope="row">
                            Перевод из ранее накопленного резерва
                        </th>
                        <td>{rubles(reserve)}</td>
                    </tr>
                    <tr>
                        <td>20-е</td>
                        <th scope="row">Платёж за ноутбук</th>
                        <td>{rubles(-scheduled)}</td>
                    </tr>
                </tbody>
                <tfoot>
                    <tr>
                        <td>20-е</td>
                        <th scope="row">
                            {remainder < 0
                                ? 'Дефицит к дате платежа'
                                : 'Свободный остаток после платежа'}
                        </th>
                        <td data-loss={remainder < 0}>{rubles(remainder)}</td>
                    </tr>
                </tfoot>
            </table>
            <p className="eco-fine">
                В учебной рассрочке за ноутбук четыре платежа по 15 000 ₽. Ещё
                три платежа запланированы на 20-е следующих месяцев.
            </p>
        </>
    );
}

function Insurance({ step }: { step: number }) {
    const { losses } = insuranceStages[step];
    const result = insuranceScenario(losses);
    const rows = [
        ['Заработанная премия', result.earnedPremium],
        ['Состоявшиеся убытки', -losses],
        ['Расходы', -result.expenses],
        ['Страховой результат', result.underwritingResult],
        ['Чистый финансовый результат', result.financialResult],
    ] as const;

    return (
        <div className="eco-insurance">
            <table
                className="eco-ledger"
                aria-label="Учебный отчёт в миллионах рублей"
            >
                <tbody>
                    {rows.map(([label, amount]) => (
                        <tr key={label}>
                            <th scope="row">{label}</th>
                            <td>
                                {amount > 0 ? '+' : ''}
                                {amount}
                            </td>
                        </tr>
                    ))}
                </tbody>
                <tfoot>
                    <tr>
                        <th scope="row">Результат до налога</th>
                        <td data-loss={result.profit < 0}>
                            {result.profit > 0 ? '+' : ''}
                            {result.profit}
                        </td>
                    </tr>
                </tfoot>
            </table>
            <div className="eco-ratio">
                <strong data-loss={result.combinedRatio > 100}>
                    {percentage(result.combinedRatio)}
                </strong>
                <p>Комбинированный коэффициент</p>
                <small>Доля убытков и расходов в заработанной премии.</small>
            </div>
        </div>
    );
}

const models = {
    payment: Payment,
    'card-payment': CardPayment,
    'interbank-payment': InterbankPayment,
    credit: Credit,
    budget: Budget,
    insurance: Insurance,
};

export default function EcosystemsInteraction({
    model,
    presentationStep,
    onPresentationStepChange,
}: InteractionProps) {
    const [localStep, setLocalStep] = useState(0);
    const options = stages[model];
    const step = Math.max(
        0,
        Math.min(options.length - 1, presentationStep ?? localStep),
    );
    const select = onPresentationStepChange ?? setLocalStep;
    const Model = models[model];

    return (
        <div className="eco-interaction">
            <div className="eco-steps" aria-label="Этапы разбора">
                {options.map(({ label }, index) => (
                    <button
                        key={label}
                        type="button"
                        aria-pressed={index === step}
                        onClick={() => select(index)}
                    >
                        {label}
                    </button>
                ))}
            </div>
            <div className="eco-result" aria-live="polite">
                <Model step={step} />
            </div>
        </div>
    );
}
