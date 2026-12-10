"use strict";

const DreamStorage = (() => {
    const STORAGE_KEY = "dreamlist_v1";
    const MAX_AMOUNT = 10000000000;
    const categories = ["tech", "style", "home", "travel", "hobby", "other"];

    // Початкові демонстраційні записи.
    const initialWishes = [
        {
            id: "wish-1",
            name: "Бездротові навушники",
            category: "tech",
            price: 350000,
            saved: 245000,
            image: "",
            createdAt: 3
        },
        {
            id: "wish-2",
            name: "Механічна клавіатура",
            category: "tech",
            price: 280000,
            saved: 112000,
            image: "",
            createdAt: 2
        },
        {
            id: "wish-3",
            name: "Настільна лампа",
            category: "home",
            price: 150000,
            saved: 150000,
            image: "",
            createdAt: 1
        }
    ];

    function isValid(wish) {
        return wish &&
            typeof wish.id === "string" &&
            typeof wish.name === "string" &&
            wish.name.trim().length > 0 &&
            wish.name.length <= 80 &&
            categories.includes(wish.category) &&
            Number.isSafeInteger(wish.price) &&
            wish.price > 0 &&
            wish.price <= MAX_AMOUNT &&
            Number.isSafeInteger(wish.saved) &&
            wish.saved >= 0 &&
            wish.saved <= wish.price &&
            typeof wish.image === "string" &&
            Number.isFinite(wish.createdAt);
    }

    function load() {
        try {
            const stored = localStorage.getItem(STORAGE_KEY);
            if (stored !== null) {
                const parsed = JSON.parse(stored);
                if (!Array.isArray(parsed) || !parsed.every(isValid)) {
                    throw new Error("Некоректні збережені дані");
                }
                if (new Set(parsed.map(wish => wish.id)).size !== parsed.length) {
                    throw new Error("Повторювані ідентифікатори");
                }
                return parsed;
            }
        } catch (error) {
            console.error("Помилка завантаження:", error);
        }
        const initial = initialWishes.map(wish => ({ ...wish }));
        save(initial);
        return initial;
    }

    function save(wishes) {
        try {
            if (!wishes.every(isValid)) {
                throw new Error("Некоректні дані");
            }
            localStorage.setItem(STORAGE_KEY, JSON.stringify(wishes));
            return true;
        } catch (error) {
            console.error("Помилка збереження:", error);
            return false;
        }
    }

    return { load, save };
})();