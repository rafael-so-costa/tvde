/**
 * Verificacao local do NIF/NIPC portugues.
 * O servidor continua a ser a autoridade final.
 */
export function isValidPortugueseNif(value: string): boolean {
    const nif = value
        .trim()
        .toUpperCase()
        .replace(/^PT/, "")
        .replace(/[\s.-]+/g, "");

    if (!/^\d{9}$/.test(nif)) return false;
    if (new Set(nif).size === 1) return false;

    let sum = 0;

    for (let i = 0; i < 8; i++) {
        sum += Number(nif[i]) * (9 - i);
    }

    let check = 11 - (sum % 11);
    if (check >= 10) check = 0;

    return Number(nif[8]) === check;
}