import {
    AsYouType,
    getCountries,
    getCountryCallingCode,
    parsePhoneNumberFromString,
} from "libphonenumber-js";

import type { CountryCode } from "libphonenumber-js";

function digits(value: string): string {
    return value.replace(/\D/g, "");
}

function validNif(value: string): boolean {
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

function flag(code: string): string {
    return [...code]
        .map(letter =>
            String.fromCodePoint(127397 + letter.charCodeAt(0))
        )
        .join("");
}

function mountPhone(id: string): void {
    const element = document.getElementById(id);

    if (!(element instanceof HTMLInputElement)) return;

    // Preservar o tipo dentro das funcoes internas.
    const input: HTMLInputElement = element;

    const original = input.value.trim();
    const fieldName = input.name;

    const normalized = original.startsWith("00")
        ? `+${original.slice(2)}`
        : original;

    const parsedOriginal = parsePhoneNumberFromString(
        normalized,
        "PT"
    );

    let country: CountryCode =
        parsedOriginal?.country ?? "PT";

    let national = parsedOriginal
        ? digits(parsedOriginal.nationalNumber)
        : digits(original);

    const hidden = document.createElement("input");
    hidden.type = "hidden";
    hidden.name = fieldName;

    const wrapper = document.createElement("div");
    wrapper.className = "flex w-full min-w-0 gap-2";

    const select = document.createElement("select");

    select.setAttribute(
        "aria-label",
        id === "phone"
            ? "País e indicativo do utilizador"
            : "País e indicativo da empresa"
    );

    select.className =
        "h-12 w-32 shrink-0 rounded-xl border " +
        "border-slate-200 bg-white px-2 text-sm text-slate-900";

    let labels: Intl.DisplayNames | null = null;

    try {
        labels = new Intl.DisplayNames(
            ["pt-PT", "pt"],
            { type: "region" }
        );
    } catch {
        labels = null;
    }

    const countryOptions = getCountries().sort((a, b) => {
        if (a === "PT") return -1;
        if (b === "PT") return 1;

        return (labels?.of(a) ?? a).localeCompare(
            labels?.of(b) ?? b,
            "pt"
        );
    });

    for (const code of countryOptions) {
        const option = document.createElement("option");

        option.value = code;
        option.textContent =
            `${flag(code)} ${code} +${getCountryCallingCode(code)}`;

        select.appendChild(option);
    }

    select.value = country;

    input.removeAttribute("name");
    input.classList.add("min-w-0", "flex-1");
    input.autocomplete = "tel-national";
    input.placeholder = "912 345 678";

    const parent = input.parentNode;

    if (!parent) return;

    parent.insertBefore(wrapper, input);

    wrapper.appendChild(select);
    wrapper.appendChild(input);
    wrapper.appendChild(hidden);

    function update(): void {
        const dial = getCountryCallingCode(country);

        national = national.slice(
            0,
            15 - dial.length
        );

        input.value = new AsYouType(country).input(national);

        const e164 = national
            ? `+${dial}${national}`
            : "";

        hidden.value = e164;

        if (!national) {
            input.setCustomValidity("");
            return;
        }

        const parsed = parsePhoneNumberFromString(e164);

        input.setCustomValidity(
            parsed?.isValid() && parsed.country === country
                ? ""
                : "Introduza um número válido para o país selecionado."
        );
    }

    select.addEventListener("change", () => {
        country = select.value as CountryCode;
        update();
    });

    input.addEventListener("input", () => {
        const value = input.value.trim();

        if (value.startsWith("+") || value.startsWith("00")) {
            const parsed = parsePhoneNumberFromString(
                value.startsWith("00")
                    ? `+${value.slice(2)}`
                    : value
            );

            if (parsed?.country) {
                country = parsed.country;
                select.value = country;
                national = digits(parsed.nationalNumber);
                update();
                return;
            }
        }

        national = digits(value);
        update();
    });

    update();
}

function initialize(): void {
    const form = document.getElementById("saas-register-form");

    if (!(form instanceof HTMLFormElement)) return;

    mountPhone("phone");
    mountPhone("company_phone");

    const nif = document.getElementById("company_nif");

    if (nif instanceof HTMLInputElement) {
        const validate = () => {
            nif.setCustomValidity(
                nif.value.trim() === "" || validNif(nif.value)
                    ? ""
                    : "Introduza um NIF/NIPC português válido."
            );
        };

        nif.addEventListener("input", validate);
        nif.addEventListener("blur", validate);

        validate();
    }
}

if (document.readyState === "loading") {
    document.addEventListener(
        "DOMContentLoaded",
        initialize,
        { once: true }
    );
} else {
    initialize();
}