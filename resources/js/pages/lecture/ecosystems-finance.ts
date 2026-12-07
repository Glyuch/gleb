const purchasePrice = 60_000;

export function creditScenario(
    annualRate: number,
    riskWeight: number,
    portfolioLimit: number,
) {
    const months = 12;
    const monthlyRate = annualRate / 1200;
    const monthlyPayment =
        monthlyRate === 0
            ? purchasePrice / months
            : (purchasePrice * monthlyRate) /
              (1 - (1 + monthlyRate) ** -months);
    const monthlyIncome = 60_000;
    const otherDebtPayments = 25_000;
    const debtBurden =
        ((otherDebtPayments + monthlyPayment) / monthlyIncome) * 100;

    const bankCapital = 1_008_000;
    const currentRiskWeightedAssets = 10_000_000;
    const capitalTarget = 0.1;
    const additionalRiskWeightedAssets = (purchasePrice * riskWeight) / 100;
    const capitalHeadroom =
        bankCapital -
        (currentRiskWeightedAssets + additionalRiskWeightedAssets) *
            capitalTarget;

    const totalIssuance = 1_000_000;
    const riskyIssuance = 180_000;
    const limit = portfolioLimit / 100;
    const availableIssuance = Math.max(
        0,
        Math.floor((limit * totalIssuance - riskyIssuance) / (1 - limit)),
    );
    const shareAfterLoan =
        ((riskyIssuance + purchasePrice) / (totalIssuance + purchasePrice)) *
        100;

    return {
        monthlyPayment,
        debtBurden,
        capitalHeadroom,
        availableIssuance,
        shareAfterLoan,
    };
}

export function budgetScenario(extraExpense: number, fromReserve: number) {
    const available = 18_000;
    const scheduled = 15_000;

    return {
        available,
        scheduled,
        remainder: available - scheduled - extraExpense + fromReserve,
    };
}

export function insuranceScenario(incurredLosses: number) {
    const earnedPremium = 100;
    const expenses = 30;
    const financialResult = 4;
    const underwritingResult = earnedPremium - incurredLosses - expenses;
    const combinedRatio = ((incurredLosses + expenses) / earnedPremium) * 100;

    return {
        earnedPremium,
        expenses,
        financialResult,
        underwritingResult,
        combinedRatio,
        profit: underwritingResult + financialResult,
    };
}
