"use strict";

const $ = selector => document.querySelector(selector);
let wishes = DreamStorage.load();
let toastTimer;
let confettiTimer;
const cards = new Map();
const reducedMotion = window.matchMedia("(prefers-reduced-motion: reduce)");

const categories = {
    tech: { name: "Техніка", icon: "🎧" },
    style: { name: "Стиль та краса", icon: "👜" },
    home: { name: "Дім та затишок", icon: "💡" },
    travel: { name: "Подорожі", icon: "✈️" },
    hobby: { name: "Хобі", icon: "🎨" },
    other: { name: "Інше", icon: "🎁" }
};

const moneyFormat = new Intl.NumberFormat("uk-UA", {
    style: "currency",
    currency: "UAH",
    minimumFractionDigits: 0,
    maximumFractionDigits: 2
});

function money(cents) {
    return moneyFormat.format(cents / 100);
}

function toCents(value) {
    return value.trim() === "" ? NaN : Math.round(Number(value) * 100);
}

// Прогрес обчислюється з актуальних даних масиву.
function getProgress(wish) {
    return wish.price > 0
        ? Math.min(100, wish.saved / wish.price * 100)
        : 0;
}

function percentText(percent) {
    return percent >= 100 ? "100%" : `${Math.floor(percent)}%`;
}

function motionAllowed() {
    return !document.body.classList.contains("motion-disabled") &&
        !reducedMotion.matches;
}

// JavaScript змінює ширину, а CSS виконує анімацію.
function updateProgress(track, fill, percent) {
    const value = Math.max(0, Math.min(100, percent));
    fill.style.width = `${value}%`;
    track.setAttribute("aria-valuenow", value.toFixed(2));
}

function updateStatistics() {
    const price = wishes.reduce((sum, wish) => sum + wish.price, 0);
    const saved = wishes.reduce((sum, wish) => sum + wish.saved, 0);
    const completed = wishes.filter(wish => wish.saved >= wish.price).length;
    const percent = price > 0 ? saved / price * 100 : 0;

    $("#total-price").textContent = money(price);
    $("#total-saved").textContent = money(saved);
    $("#total-remaining").textContent = money(price - saved);
    $("#total-completed").textContent = `${completed} / ${wishes.length}`;
    $("#overall-percent").textContent = percentText(percent);
    $("#wish-count").textContent = `Усього бажань: ${wishes.length}`;
    updateProgress($("#overall-track"), $("#overall-fill"), percent);
}

function safeImageUrl(value) {
    if (!value) return "";
    try {
        const url = new URL(value);
        return ["http:", "https:"].includes(url.protocol) ? url.href : "";
    } catch {
        return "";
    }
}

function getIcon(wish) {
    const name = wish.name.toLowerCase();
    if (name.includes("клавіатур")) return "⌨️";
    if (name.includes("камер") || name.includes("фотоапарат")) return "📷";
    if (name.includes("телефон")) return "📱";
    if (name.includes("книг")) return "📚";
    return categories[wish.category].icon;
}

// Створюємо DOM-елементи картки.
// Дані користувача вставляються через textContent.
function createCard(wish) {
    const card = document.createElement("article");
    card.className = "wish-card entering";
    card.dataset.id = wish.id;
    card.innerHTML = `
        <div class="wish-cover">
            <span class="cover-symbol"></span>
            <span class="category-tag"></span>
        </div>
        <div class="wish-content">
            <div>
                <h3 class="wish-title"></h3>
                <p class="wish-price"></p>
            </div>
            <div class="wish-progress-heading">
                <span>Накопичено на купівлю</span>
                <strong class="wish-percent">0%</strong>
            </div>
            <div class="progress-track" role="progressbar"
                 aria-valuemin="0" aria-valuemax="100" aria-valuenow="0">
                <div class="progress-fill"></div>
            </div>
            <div class="savings-info">
                <span class="saved-info"></span>
                <span class="remaining-info"></span>
            </div>
            <span class="completed-message" hidden>✓ Фінансової цілі досягнуто!</span>
            <div class="card-actions">
                <button class="button deposit-button" type="button">＋ Поповнити</button>
                <button class="icon-button edit-button" type="button"
                        title="Редагувати" aria-label="Редагувати">✎</button>
                <button class="icon-button delete-button" type="button"
                        title="Видалити" aria-label="Видалити">×</button>
            </div>
        </div>`;

    card.querySelector(".deposit-button").addEventListener("click", () => {
        openDeposit(wish.id);
    });
    card.querySelector(".edit-button").addEventListener("click", () => {
        openWishDialog(wish.id);
    });
    card.querySelector(".delete-button").addEventListener("click", () => {
        deleteWish(wish.id);
    });
    card.addEventListener("animationend", event => {
        if (event.target === card) {
            card.classList.remove("entering", "goal-achieved");
        }
    });
    cards.set(wish.id, card);
    return card;
}

// Оновлюємо наявну картку без її повторного створення.
// Це дозволяє CSS transition анімувати зміну ширини.
function updateCard(card, wish) {
    const percent = getProgress(wish);
    const completed = wish.saved >= wish.price;
    const cover = card.querySelector(".wish-cover");
    const imageUrl = safeImageUrl(wish.image);

    cover.className = `wish-cover ${wish.category}`;
    card.querySelector(".cover-symbol").textContent = getIcon(wish);
    card.querySelector(".category-tag").textContent = categories[wish.category].name;

    if (card.dataset.image !== imageUrl) {
        cover.querySelector(".wish-photo")?.remove();
        card.dataset.image = imageUrl;

        if (imageUrl) {
            const image = document.createElement("img");
            image.className = "wish-photo";
            image.alt = wish.name;
            image.loading = "lazy";
            image.referrerPolicy = "no-referrer";
            image.addEventListener("error", () => image.remove());
            cover.prepend(image);
            image.src = imageUrl;
        }
    }

    card.classList.toggle("completed", completed);
    card.querySelector(".wish-title").textContent = wish.name;
    card.querySelector(".wish-price").textContent = `Вартість: ${money(wish.price)}`;
    card.querySelector(".wish-percent").textContent = percentText(percent);
    card.querySelector(".saved-info").textContent = `Зібрано: ${money(wish.saved)}`;
    card.querySelector(".remaining-info").textContent =
        `Ще: ${money(wish.price - wish.saved)}`;

    const track = card.querySelector(".progress-track");
    track.setAttribute("aria-label", `Прогрес накопичень: ${wish.name}`);
    updateProgress(track, card.querySelector(".progress-fill"), percent);

    card.querySelector(".completed-message").hidden = !completed;
    const depositButton = card.querySelector(".deposit-button");
    depositButton.disabled = completed;
    depositButton.textContent = completed ? "✓ Ціль досягнуто" : "＋ Поповнити";
}

function getVisibleWishes() {
    const search = $("#search").value.trim().toLowerCase();
    const filter = $("#filter").value;
    const sort = $("#sort").value;

    const result = wishes.filter(wish => {
        const matchesSearch = wish.name.toLowerCase().includes(search) ||
            categories[wish.category].name.toLowerCase().includes(search);
        const completed = wish.saved >= wish.price;
        const matchesFilter = filter === "all" ||
            (filter === "active" && !completed) ||
            (filter === "completed" && completed);
        return matchesSearch && matchesFilter;
    });

    if (sort === "progress") {
        result.sort((a, b) => getProgress(b) - getProgress(a));
    } else if (sort === "price-asc") {
        result.sort((a, b) => a.price - b.price);
    } else if (sort === "price-desc") {
        result.sort((a, b) => b.price - a.price);
    } else {
        result.sort((a, b) => b.createdAt - a.createdAt);
    }
    return result;
}

function render() {
    const grid = $("#wish-grid");
    const visible = getVisibleWishes();
    const visibleIds = new Set(visible.map(wish => wish.id));

    for (const [id, card] of cards) {
        if (!visibleIds.has(id)) {
            card.remove();
            cards.delete(id);
        }
    }

    visible.forEach((wish, index) => {
        let card = cards.get(wish.id);

        if (!card) {
            card = createCard(wish);
            grid.append(card);
            // Фіксуємо початкову ширину перед її зміною.
            card.getBoundingClientRect();
        }

        updateCard(card, wish);

        if (grid.children[index] !== card) {
            grid.insertBefore(card, grid.children[index] || null);
        }
    });

    $("#empty-state").hidden = visible.length > 0;
    updateStatistics();
}

function showToast(message) {
    clearTimeout(toastTimer);
    const toast = $("#toast");
    toast.textContent = message;
    toast.classList.add("visible");

    toastTimer = setTimeout(() => {
        toast.classList.remove("visible");
    }, 3000);
}

function persist(nextWishes) {
    if (!DreamStorage.save(nextWishes)) {
        showToast("Не вдалося зберегти дані.");
        return false;
    }
    wishes = nextWishes;
    render();
    return true;
}

// Відкриття форми створення або редагування.
function openWishDialog(id = null) {
    $("#wish-form").reset();
    $("#wish-error").textContent = "";

    const wish = wishes.find(item => item.id === id);
    $("#dialog-title").textContent = wish ? "Редагування бажання" : "Нове бажання";
    $("#wish-id").value = wish ? wish.id : "";
    $("#wish-name").value = wish ? wish.name : "";
    $("#wish-category").value = wish ? wish.category : "tech";
    $("#wish-price").value = wish ? wish.price / 100 : "";
    $("#wish-saved").value = wish ? wish.saved / 100 : 0;
    $("#wish-image").value = wish ? wish.image : "";

    $("#wish-dialog").showModal();
}

$("#wish-form").addEventListener("submit", event => {
    event.preventDefault();

    const id = $("#wish-id").value;
    const name = $("#wish-name").value.trim();
    const price = toCents($("#wish-price").value);
    const saved = toCents($("#wish-saved").value);
    const image = $("#wish-image").value.trim();
    const error = $("#wish-error");

    if (!name || name.length > 80) {
        error.textContent = "Введіть коректну назву бажання.";
        return;
    }
    if (!Number.isSafeInteger(price) || price <= 0 || price > 10000000000) {
        error.textContent = "Введіть коректну вартість товару.";
        return;
    }
    if (!Number.isSafeInteger(saved) || saved < 0 || saved > price) {
        error.textContent = "Накопичена сума не може перевищувати вартість.";
        return;
    }
    if (image && !safeImageUrl(image)) {
        error.textContent = "Посилання має починатися з http:// або https://.";
        return;
    }

    const existing = wishes.find(wish => wish.id === id);
    const wish = {
        id: existing ? existing.id : crypto.randomUUID(),
        name,
        category: $("#wish-category").value,
        price,
        saved,
        image,
        createdAt: existing ? existing.createdAt : Date.now()
    };

    const nextWishes = existing
        ? wishes.map(item => item.id === id ? wish : item)
        : [...wishes, wish];

    if (!persist(nextWishes)) return;

    $("#wish-dialog").close();
    showToast(existing ? "Бажання оновлено ♡" : "Нове бажання додано ♡");

    if (wish.saved === wish.price && (!existing || existing.saved < existing.price)) {
        celebrate(wish.id);
    }
});

// Поповнення накопичень.
function openDeposit(id) {
    const wish = wishes.find(item => item.id === id);
    if (!wish || wish.saved >= wish.price) return;

    $("#deposit-form").reset();
    $("#deposit-error").textContent = "";
    $("#deposit-id").value = id;
    $("#deposit-name").textContent =
        `${wish.name} — залишилося ${money(wish.price - wish.saved)}`;
    $("#deposit-amount").max = (wish.price - wish.saved) / 100;
    $("#deposit-dialog").showModal();
}

$("#deposit-form").addEventListener("submit", event => {
    event.preventDefault();

    const id = $("#deposit-id").value;
    const amount = toCents($("#deposit-amount").value);
    const wish = wishes.find(item => item.id === id);
    const error = $("#deposit-error");

    if (!wish || !Number.isSafeInteger(amount) || amount <= 0) {
        error.textContent = "Введіть додатну суму поповнення.";
        return;
    }
    if (amount > wish.price - wish.saved) {
        error.textContent = "Сума перевищує залишок до фінансової цілі.";
        return;
    }

    const updated = { ...wish, saved: wish.saved + amount };
    const nextWishes = wishes.map(item => item.id === id ? updated : item);

    if (!persist(nextWishes)) return;

    $("#deposit-dialog").close();

    if (updated.saved === updated.price) {
        showToast("Вітаємо! Фінансової цілі досягнуто ♡");
        celebrate(id);
    } else {
        showToast(`Накопичення поповнено на ${money(amount)}`);
    }
});

function deleteWish(id) {
    const wish = wishes.find(item => item.id === id);
    if (!wish) return;

    if (confirm(`Видалити бажання «${wish.name}»?`)) {
        if (persist(wishes.filter(item => item.id !== id))) {
            showToast("Бажання видалено.");
        }
    }
}

// Одноразова CSS-анімація конфеті при досягненні 100%.
function celebrate(id) {
    if (!motionAllowed()) return;

    const card = cards.get(id);

    if (card) {
        card.classList.remove("entering", "goal-achieved");
        card.getBoundingClientRect();
        card.classList.add("goal-achieved");
    }

    clearConfetti();
    const colors = ["#c47db1", "#b5a0e8", "#86c9a5", "#f4bd98", "#f1a9cf"];
    const layer = $("#confetti");

    for (let i = 0; i < 45; i++) {
        const piece = document.createElement("span");
        piece.className = "confetti-piece";
        piece.style.left = `${Math.random() * 100}%`;
        piece.style.backgroundColor = colors[i % colors.length];
        piece.style.setProperty("--duration", `${1.2 + Math.random()}s`);
        piece.style.setProperty("--drift", `${Math.random() * 180 - 90}px`);
        piece.addEventListener("animationend", () => piece.remove(), { once: true });
        layer.append(piece);
    }

    // Резервне очищення після завершення анімації.
    confettiTimer = setTimeout(clearConfetti, 2600);
}

function clearConfetti() {
    clearTimeout(confettiTimer);
    $("#confetti").replaceChildren();
}

function updateMotionButton() {
    const disabled = document.body.classList.contains("motion-disabled");
    const button = $("#motion-toggle");

    button.setAttribute("aria-pressed", String(disabled));
    button.textContent = reducedMotion.matches
        ? "Анімації: системне обмеження"
        : disabled ? "Анімації: вимкнено" : "Анімації: увімкнено";
}

$("#motion-toggle").addEventListener("click", () => {
    document.body.classList.toggle("motion-disabled");
    if (!motionAllowed()) clearConfetti();
    updateMotionButton();
});

reducedMotion.addEventListener("change", () => {
    if (!motionAllowed()) clearConfetti();
    updateMotionButton();
});

// При переході на іншу вкладку прибираємо конфеті.
document.addEventListener("visibilitychange", () => {
    if (document.hidden) clearConfetti();
});

$("#add-wish").addEventListener("click", () => openWishDialog());
$("#add-wish-secondary").addEventListener("click", () => openWishDialog());
$("#search").addEventListener("input", render);
$("#filter").addEventListener("change", render);
$("#sort").addEventListener("change", render);

document.querySelectorAll("[data-close]").forEach(button => {
    button.addEventListener("click", () => {
        document.getElementById(button.dataset.close).close();
    });
});

document.querySelectorAll("[data-amount]").forEach(button => {
    button.addEventListener("click", () => {
        const input = $("#deposit-amount");
        input.value = Math.min(Number(button.dataset.amount), Number(input.max));
    });
});

updateMotionButton();
render();