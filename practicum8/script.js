const search = document.getElementById('search');
const results = document.getElementById('results');
const addTaskForm = document.getElementById('addTaskForm');
const statusMessage = document.getElementById('ajax-status');
const csrfToken = document.getElementById('csrf_token').value;
const API_URL = 'api.php?resource=tasks';
let latestRequest = 0;

// Повідомлення про результат операції
function showStatus(message, error = false) {
    statusMessage.textContent = message;
    statusMessage.style.color = error ? 'darkred' : 'green';
}

// Повідомлення всередині таблиці
function showTableMessage(message) {
    results.replaceChildren();
    const cell = results.insertRow().insertCell();
    cell.colSpan = 6;
    cell.textContent = message;
}

// Оформлення виконаного завдання
function paintRow(row, done) {
    row.classList.toggle('done', Number(done) === 1);
}

// Перевірка відповіді API
async function parseJson(response) {
    if (response.status === 401) {
        window.location.replace('login.php');
        throw new Error('Необхідно увійти до облікового запису');
    }
    let result;
    try {
        result = await response.json();
    } catch {
        throw new Error('Сервер повернув некоректний JSON');
    }
    if (!result || typeof result !== 'object') {
        throw new Error('Некоректна відповідь сервера');
    }
    if (!response.ok || result.success !== true) {
        throw new Error(result.error || `Помилка HTTP ${response.status}`);
    }
    if (!Object.prototype.hasOwnProperty.call(result, 'data')) {
        throw new Error('У відповіді відсутнє поле data');
    }
    return result.data;
}

// Додавання завдання до таблиці
function appendTask(task) {
    const row = results.insertRow();
    row.insertCell().textContent = task.id;
    const titleCell = row.insertCell();
    titleCell.textContent = task.title;
    titleCell.className = 'task-title';
    row.insertCell().textContent = task.due_date ?? '—';
    row.insertCell().textContent = task.priority;
    const checkCell = row.insertCell();
    const checkbox = document.createElement('input');
    checkbox.type = 'checkbox';
    checkbox.checked = Number(task.done) === 1;
    checkbox.disabled = checkbox.checked;
    checkbox.setAttribute('aria-label', `Виконано: ${task.title}`);

    // Позначення завдання виконаним
    checkbox.addEventListener('change', async () => {
        if (!checkbox.checked) {
            return;
        }
        checkbox.disabled = true;
        try {
            const response = await fetch(API_URL + '&action=complete', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': csrfToken
                },
                body: JSON.stringify({id: Number(task.id)})
            });
            const updatedTask = await parseJson(response);
            if (Number(updatedTask.done) !== 1) {
                throw new Error('Не вдалося оновити статус');
            }
            checkbox.checked = true;
            paintRow(row, updatedTask.done);
            showStatus('Завдання позначено виконаним');
        } catch (error) {
            checkbox.checked = false;
            checkbox.disabled = false;
            paintRow(row, 0);
            showStatus(error.message, true);
        }
    });
    checkCell.append(checkbox);
    paintRow(row, task.done);

    // Редагування завдання
    const actions = row.insertCell();
    actions.className = 'actions';
    const edit = document.createElement('a');
    edit.href = 'edit.php?id=' + encodeURIComponent(task.id);
    edit.textContent = 'Редагувати';
    actions.append(edit, ' ');

    // Видалення через POST із CSRF-токеном
    const form = document.createElement('form');
    form.method = 'POST';
    form.action = 'delete.php';
    const hidden = document.createElement('input');
    hidden.type = 'hidden';
    hidden.name = 'id';
    hidden.value = task.id;
    const tokenInput = document.createElement('input');
    tokenInput.type = 'hidden';
    tokenInput.name = 'csrf_token';
    tokenInput.value = csrfToken;
    const remove = document.createElement('button');
    remove.type = 'submit';
    remove.textContent = 'Видалити';
    form.addEventListener('submit', event => {
        if (!confirm('Видалити завдання?')) {
            event.preventDefault();
        }
    });
    form.append(hidden, tokenInput, remove);
    actions.append(form);
}

// Завантаження власних завдань
async function loadTasks() {
    const requestNumber = ++latestRequest;
    try {
        const response = await fetch(
            API_URL + '&q=' + encodeURIComponent(search.value.trim()),
            {
                method: 'GET',
                cache: 'no-store'
            }
        );
        const tasks = await parseJson(response);
        if (requestNumber !== latestRequest) {
            return false;
        }
        if (!Array.isArray(tasks)) {
            throw new Error('Некоректний формат списку завдань');
        }
        results.replaceChildren();
        if (tasks.length === 0) {
            showTableMessage('Завдань не знайдено');
        } else {
            tasks.forEach(appendTask);
        }
        return true;
    } catch (error) {
        if (requestNumber !== latestRequest) {
            return false;
        }
        showTableMessage('Не вдалося завантажити завдання');
        showStatus(error.message, true);
        return false;
    }
}

// Живий пошук за пріоритетом
search.addEventListener('input', loadTasks);

// Створення нового завдання
addTaskForm.addEventListener('submit', async event => {
    event.preventDefault();
    const button = addTaskForm.querySelector('button[type="submit"]');
    button.disabled = true;
    try {
        const formData = new FormData(addTaskForm);
        const data = {
            title: formData.get('title'),
            due_date: formData.get('due_date') || null,
            priority: formData.get('priority')
        };
        const response = await fetch(API_URL, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-Token': csrfToken
            },
            body: JSON.stringify(data)
        });
        await parseJson(response);
        addTaskForm.reset();
        search.value = '';
        if (await loadTasks()) {
            showStatus('Завдання успішно додано');
        }
    } catch (error) {
        showStatus(error.message, true);
    } finally {
        button.disabled = false;
    }
});

// Початкове завантаження
loadTasks();