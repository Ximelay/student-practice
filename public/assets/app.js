const state = {
    access: localStorage.getItem('access_token'),
    refresh: localStorage.getItem('refresh_token'),
    user: null,
    tasks: [],
    users: [],
    groups: [],
    page: 1,
    chart: null
};

const labels = {
    new: 'Новая',
    assigned: 'Назначена',
    in_progress: 'В работе',
    done: 'Готово',
    pending: 'На проверке',
    approved: 'Принято',
    rejected: 'Отклонено',
    on_revision: 'На доработке',
    admin: 'Админ',
    mentor: 'Ментор',
    intern: 'Практикант'
};

const $ = (selector) => document.querySelector(selector);
const $$ = (selector) => [...document.querySelectorAll(selector)];

function formData(form) {
    return Object.fromEntries(new FormData(form).entries());
}

function showAlert(text, type = 'ok') {
    $('#alert').innerHTML = text ? `<div class="flash ${type}">${escapeHtml(text)}</div>` : '';
}

function showFormMessage(form, text, type = 'bad') {
    let message = form.querySelector('.form-message');

    if (!message) {
        message = document.createElement('div');
        message.className = 'form-message';
        message.setAttribute('role', 'alert');
        const title = form.querySelector('h2');
        if (title) {
            title.after(message);
        } else {
            form.prepend(message);
        }
    }

    message.className = `form-message ${type}`;
    message.textContent = text;
}

function clearFormMessage(form) {
    if (!form) {
        return;
    }

    form.querySelector('.form-message')?.remove();
}

function clearValidation(form) {
    clearFormMessage(form);
    form.querySelectorAll('.invalid').forEach((field) => field.classList.remove('invalid'));
    form.querySelectorAll('.field-error').forEach((error) => error.remove());
}

function setFieldError(field, text) {
    field.classList.add('invalid');
    const error = document.createElement('span');
    error.className = 'field-error';
    error.textContent = text;
    const label = field.closest('label');

    if (label) {
        label.appendChild(error);
    } else {
        field.insertAdjacentElement('afterend', error);
    }
}

function validateForm(form) {
    clearValidation(form);
    let valid = true;

    form.querySelectorAll('input, textarea, select').forEach((field) => {
        if (field.type === 'hidden' || field.disabled) {
            return;
        }

        const value = String(field.value || '').trim();
        let message = '';

        if (field.required && value === '') {
            message = 'Заполните поле';
        } else if (field.type === 'email' && value !== '' && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value)) {
            message = 'Введите корректный email';
        } else if (field.type === 'url' && value !== '' && !/^https?:\/\/.+\..+/.test(value)) {
            message = 'Введите корректную ссылку';
        } else if (field.minLength > 0 && value.length > 0 && value.length < field.minLength) {
            message = `Минимум ${field.minLength} символов`;
        } else if (field.type === 'number' && value !== '' && field.min !== '' && Number(value) < Number(field.min)) {
            message = `Минимум ${field.min}`;
        } else if (field.type === 'number' && value !== '' && field.max !== '' && Number(value) > Number(field.max)) {
            message = `Максимум ${field.max}`;
        }

        if (message !== '') {
            valid = false;
            setFieldError(field, message);
        }
    });

    if (!valid) {
        showFormMessage(form, 'Проверьте выделенные поля');
        form.querySelector('.invalid')?.focus();
    }

    return valid;
}

function bindValidationReset(scope = document) {
    scope.querySelectorAll('input, textarea, select').forEach((field) => {
        field.addEventListener('input', () => {
            field.classList.remove('invalid');
            field.closest('label')?.querySelector('.field-error')?.remove();
            field.parentElement?.querySelector('.field-error')?.remove();
            clearFormMessage(field.closest('form'));
        });
        field.addEventListener('change', () => {
            field.classList.remove('invalid');
            field.closest('label')?.querySelector('.field-error')?.remove();
            field.parentElement?.querySelector('.field-error')?.remove();
            clearFormMessage(field.closest('form'));
        });
    });
}

function escapeHtml(text) {
    return String(text ?? '').replace(/[&<>"']/g, (char) => ({
        '&': '&amp;',
        '<': '&lt;',
        '>': '&gt;',
        '"': '&quot;',
        "'": '&#039;'
    }[char]));
}

async function api(path, options = {}) {
    const headers = options.headers || {};
    headers.Accept = 'application/json';

    if (!(options.body instanceof FormData)) {
        headers['Content-Type'] = 'application/json';
    }

    if (state.access) {
        headers.Authorization = `Bearer ${state.access}`;
    }

    const response = await fetch(path, {...options, headers});

    if (response.status === 401 && state.refresh && path !== '/api/auth/refresh') {
        const ok = await refreshTokens();

        if (ok) {
            return api(path, options);
        }
    }

    const data = await response.json().catch(() => ({}));

    if (!response.ok) {
        throw new Error(data.message || 'Ошибка запроса');
    }

    return data;
}

async function refreshTokens() {
    try {
        const data = await api('/api/auth/refresh', {
            method: 'POST',
            body: JSON.stringify({refresh_token: state.refresh})
        });
        saveAuth(data);
        return true;
    } catch {
        logout(false);
        return false;
    }
}

function saveAuth(data) {
    state.user = data.user;
    state.access = data.tokens.access_token;
    state.refresh = data.tokens.refresh_token;
    localStorage.setItem('access_token', state.access);
    localStorage.setItem('refresh_token', state.refresh);
}

function logout(callApi = true) {
    if (callApi && state.refresh) {
        api('/api/auth/logout', {
            method: 'POST',
            body: JSON.stringify({refresh_token: state.refresh})
        }).catch(() => {});
    }

    state.access = null;
    state.refresh = null;
    state.user = null;
    localStorage.removeItem('access_token');
    localStorage.removeItem('refresh_token');
    renderShell();
}

function renderShell() {
    const logged = !!state.user;
    $('#authPage').classList.toggle('hidden', logged);
    $('#appPage').classList.toggle('hidden', !logged);
    $('#nav').classList.toggle('hidden', !logged);

    if (!logged) {
        return;
    }

    $('#userLine').textContent = `${state.user.name}, ${labels[state.user.role]}`;
    $$('[data-admin]').forEach((item) => item.classList.toggle('hidden', state.user.role !== 'admin'));
    $$('[data-api-docs]').forEach((item) => item.classList.toggle('hidden', state.user.role === 'intern'));
    $('#newTaskBtn').classList.toggle('hidden', !['admin', 'mentor'].includes(state.user.role));
    route();
}

async function bootstrap() {
    const savedTheme = localStorage.getItem('theme');

    if (savedTheme === 'dark') {
        document.body.classList.add('dark');
    }

    if (state.access) {
        try {
            const data = await api('/api/me');
            state.user = data.user;
        } catch {
            logout(false);
        }
    }

    bindEvents();
    renderShell();
}

function bindEvents() {
    bindValidationReset();

    $('#loginForm').addEventListener('submit', async (event) => {
        event.preventDefault();

        if (!validateForm(event.target)) {
            return;
        }

        try {
            const data = await api('/api/auth/login', {
                method: 'POST',
                body: JSON.stringify(formData(event.target))
            });
            saveAuth(data);
            showAlert('Вход выполнен');
            location.hash = '#dashboard';
            renderShell();
        } catch (error) {
            showFormMessage(event.target, error.message);
        }
    });

    $('#registerForm').addEventListener('submit', async (event) => {
        event.preventDefault();

        if (!validateForm(event.target)) {
            return;
        }

        try {
            const data = await api('/api/auth/register', {
                method: 'POST',
                body: JSON.stringify(formData(event.target))
            });
            saveAuth(data);
            showAlert('Аккаунт создан');
            location.hash = '#dashboard';
            renderShell();
        } catch (error) {
            showFormMessage(event.target, error.message);
        }
    });

    $('#logoutBtn').addEventListener('click', () => logout(true));
    $('#themeBtn').addEventListener('click', () => {
        document.body.classList.toggle('dark');
        localStorage.setItem('theme', document.body.classList.contains('dark') ? 'dark' : 'light');
    });

    window.addEventListener('hashchange', route);
    $('#filters').addEventListener('submit', (event) => {
        event.preventDefault();
        state.page = 1;
        loadTasks();
    });
    $('#newTaskBtn').addEventListener('click', () => openTaskForm());
    $('#tasksCsv').addEventListener('click', () => downloadCsv('/api/export/tasks.csv', 'tasks.csv'));
    $('#tasksPdf').addEventListener('click', () => downloadCsv('/api/export/tasks.pdf', 'tasks.pdf'));
    $('#usersCsv').addEventListener('click', () => downloadCsv('/api/export/users.csv', 'users.csv'));
    $('#taskForm').addEventListener('submit', saveTask);
    $('[data-close]').addEventListener('click', () => $('#taskDialog').close());
}

function route() {
    if (!state.user) {
        return;
    }

    const hash = location.hash || '#dashboard';

    if (hash === '#users' && state.user.role !== 'admin') {
        location.hash = '#dashboard';
        return;
    }

    $('#dashboardView').classList.toggle('hidden', hash !== '#dashboard');
    $('#tasksView').classList.toggle('hidden', hash !== '#tasks');
    $('#taskView').classList.toggle('hidden', !hash.startsWith('#task/'));
    $('#usersView').classList.toggle('hidden', hash !== '#users');

    if (hash === '#dashboard') {
        $('#pageTitle').textContent = 'Дашборд';
        loadDashboard();
    }

    if (hash === '#tasks') {
        $('#pageTitle').textContent = 'Задачи';
        loadTasks();
    }

    if (hash.startsWith('#task/')) {
        $('#pageTitle').textContent = 'Задача';
        loadTask(hash.split('/')[1]);
    }

    if (hash === '#users') {
        $('#pageTitle').textContent = 'Пользователи';
        loadUsers();
    }
}

async function loadDashboard() {
    const data = await api('/api/dashboard');
    $('#stats').innerHTML = data.cards.map((item) => `<div><b>${item.value}</b><span>${escapeHtml(item.label)}</span></div>`).join('');

    if (state.chart) {
        state.chart.destroy();
    }

    state.chart = new Chart($('#doneChart'), {
        type: 'bar',
        data: {
            labels: data.chart.map((item) => item.label),
            datasets: [{
                label: 'Принятые работы',
                data: data.chart.map((item) => item.count),
                backgroundColor: '#2f6fed'
            }]
        },
        options: {
            responsive: true,
            plugins: {legend: {display: false}},
            scales: {y: {beginAtZero: true, ticks: {precision: 0}}}
        }
    });
}

async function loadTasks() {
    const params = new URLSearchParams(formData($('#filters')));
    params.set('page', state.page);
    params.set('per_page', 20);
    const data = await api(`/api/tasks?${params.toString()}`);
    state.tasks = data.data;
    renderKanban();
    renderTasksTable();
    renderPagination(data.meta);
}

function renderKanban() {
    const columns = ['new', 'assigned', 'in_progress', 'done'];
    $('#kanban').innerHTML = columns.map((column) => {
        const cards = state.tasks
            .filter((task) => task.status === column)
            .map((task) => `
                <div class="task-card ${escapeHtml(task.priority)}" draggable="true" data-task-id="${task.id}" role="link" tabindex="0">
                    <strong>${escapeHtml(task.title)}</strong>
                    <span>${escapeHtml(task.intern_name || 'Не назначено')}</span>
                    <small>${escapeHtml(task.deadline || 'Без дедлайна')}</small>
                </div>
            `).join('');
        return `<div class="column" data-status="${column}"><h2>${labels[column]}</h2>${cards}</div>`;
    }).join('');
    bindKanbanDrag();
}

function bindKanbanDrag() {
    $$('.task-card').forEach((card) => {
        let dragged = false;

        card.addEventListener('click', () => {
            if (!dragged) {
                location.hash = `#task/${card.dataset.taskId}`;
            }
            dragged = false;
        });

        card.addEventListener('keydown', (event) => {
            if (event.key === 'Enter') {
                location.hash = `#task/${card.dataset.taskId}`;
            }
        });

        card.addEventListener('dragstart', (event) => {
            dragged = true;
            event.dataTransfer.setData('text/plain', card.dataset.taskId);
            event.dataTransfer.effectAllowed = 'move';
            card.classList.add('dragging');
        });

        card.addEventListener('dragend', () => {
            card.classList.remove('dragging');
            $$('.column').forEach((column) => column.classList.remove('drop-target'));
            setTimeout(() => {
                dragged = false;
            }, 100);
        });
    });

    $$('.column').forEach((column) => {
        column.addEventListener('dragover', (event) => {
            event.preventDefault();
            column.classList.add('drop-target');
        });

        column.addEventListener('dragleave', (event) => {
            if (!column.contains(event.relatedTarget)) {
                column.classList.remove('drop-target');
            }
        });

        column.addEventListener('drop', async (event) => {
            event.preventDefault();
            column.classList.remove('drop-target');
            const taskId = event.dataTransfer.getData('text/plain');
            const status = column.dataset.status;
            await moveTask(taskId, status);
        });
    });
}

async function moveTask(taskId, status) {
    const task = state.tasks.find((item) => Number(item.id) === Number(taskId));

    if (!task || task.status === status) {
        return;
    }

    const oldStatus = task.status;
    task.status = status;
    renderKanban();
    renderTasksTable();

    try {
        await api(`/api/tasks/${taskId}/status`, {
            method: 'PATCH',
            body: JSON.stringify({status})
        });
        showAlert('Статус задачи обновлен');
    } catch (error) {
        task.status = oldStatus;
        renderKanban();
        renderTasksTable();
        showAlert(error.message, 'bad');
    }
}

function renderTasksTable() {
    $('#tasksTable').innerHTML = state.tasks.map((task) => `
        <tr>
            <td><a href="#task/${task.id}">${escapeHtml(task.title)}</a></td>
            <td>${labels[task.status]}</td>
            <td>${escapeHtml(task.mentor_name)}</td>
            <td>${escapeHtml(task.intern_name || '-')}</td>
            <td>${escapeHtml(task.deadline || '-')}</td>
        </tr>
    `).join('');
}

function renderPagination(meta) {
    const totalPages = Math.max(1, Math.ceil(meta.total / meta.per_page));
    $('#pagination').innerHTML = Array.from({length: totalPages}, (_, index) => index + 1).map((page) => `
        <button class="${page === meta.page ? 'active' : ''}" data-page="${page}">${page}</button>
    `).join('');

    $$('#pagination button').forEach((button) => {
        button.addEventListener('click', () => {
            state.page = Number(button.dataset.page);
            loadTasks();
        });
    });
}

async function loadTask(id) {
    const data = await api(`/api/tasks/${id}`);
    const task = data.data;
    const canEdit = ['admin', 'mentor'].includes(state.user.role);
    const canSubmit = state.user.role === 'intern' && Number(task.assigned_to) === Number(state.user.id);

    $('#taskView').innerHTML = `
        <div class="grid-main">
            <div>
                <div class="panel">
                    <div class="page-head">
                        <div>
                            <h2>${escapeHtml(task.title)}</h2>
                            <p>${labels[task.status]} · ${escapeHtml(task.priority)} · ${escapeHtml(task.complexity)}</p>
                        </div>
                        <div class="actions">
                            ${canEdit ? '<button id="editTaskBtn">Изменить</button>' : ''}
                            ${state.user.role === 'admin' ? '<button id="deleteTaskBtn" class="danger">Удалить</button>' : ''}
                        </div>
                    </div>
                    <p>${escapeHtml(task.description).replaceAll('\n', '<br>')}</p>
                    <p><b>Ментор:</b> ${escapeHtml(task.mentor_name)}</p>
                    <p><b>Практикант:</b> ${escapeHtml(task.intern_name || 'не назначен')}</p>
                    <p><b>Группа:</b> ${escapeHtml(task.group_name || '-')}</p>
                    <p><b>Дедлайн:</b> ${escapeHtml(task.deadline || '-')}</p>
                </div>
                <div class="panel">
                    <h2>Сдачи</h2>
                    ${canSubmit ? submissionForm(task.id) : ''}
                    ${data.submissions.map(submissionCard).join('')}
                </div>
                <div class="panel">
                    <h2>Комментарии</h2>
                    ${commentForm(task.id)}
                    ${data.comments.map(commentCard).join('')}
                </div>
            </div>
            <aside>
                <div class="panel">
                    <h2>Статус</h2>
                    <form id="statusForm" class="form small">
                        <select name="status">
                            ${['new', 'assigned', 'in_progress', 'done'].map((status) => `<option value="${status}" ${task.status === status ? 'selected' : ''}>${labels[status]}</option>`).join('')}
                        </select>
                        <button>Обновить</button>
                    </form>
                </div>
                <div class="panel">
                    <h2>История</h2>
                    ${data.history.map((item) => `<p class="history">${escapeHtml(item.created_at)}: ${escapeHtml(item.action)} ${escapeHtml(item.old_status || '')} → ${escapeHtml(item.new_status || '')}</p>`).join('')}
                </div>
            </aside>
        </div>
    `;

    $('#statusForm').addEventListener('submit', async (event) => {
        event.preventDefault();
        await api(`/api/tasks/${id}/status`, {method: 'PATCH', body: JSON.stringify(formData(event.target))});
        showAlert('Статус обновлен');
        loadTask(id);
    });

    $('#submitForm')?.addEventListener('submit', submitWork);
    $('#commentForm')?.addEventListener('submit', addComment);
    bindValidationReset($('#taskView'));
    $('#editTaskBtn')?.addEventListener('click', () => openTaskForm(task));
    $('#deleteTaskBtn')?.addEventListener('click', () => deleteTask(id));
    $$('.review-form').forEach((form) => form.addEventListener('submit', reviewSubmission));
}

function submissionForm(taskId) {
    return `
        <form id="submitForm" class="form small" data-task="${taskId}" novalidate>
            <label>GitHub ссылка<input name="github_link" type="url" placeholder="https://github.com/user/repo" required></label>
            <label>Комментарий<textarea name="comment"></textarea></label>
            <button>Сдать работу</button>
        </form>
    `;
}

function submissionCard(item) {
    return `
        <div class="submission">
            <b>${escapeHtml(item.intern_name)}</b>
            <a href="${escapeHtml(item.github_link)}" target="_blank">${escapeHtml(item.github_link)}</a>
            <span>${labels[item.status]}${item.score !== null ? `, ${item.score} баллов` : ''}</span>
            <p>${escapeHtml(item.comment || '')}</p>
            ${['admin', 'mentor'].includes(state.user.role) ? `
                <form class="inline-form review-form" data-id="${item.id}" novalidate>
                    <select name="status">
                        <option value="approved">Принять</option>
                        <option value="on_revision">На доработку</option>
                        <option value="rejected">Отклонить</option>
                    </select>
                    <input name="score" type="number" min="0" max="100" placeholder="баллы">
                    <button>Проверить</button>
                </form>
            ` : ''}
        </div>
    `;
}

function commentForm(taskId) {
    return `
        <form id="commentForm" class="form small" data-task="${taskId}" novalidate>
            <label>Текст<textarea name="text" required></textarea></label>
            <label>Оценка<input name="rating" type="number" min="1" max="5"></label>
            <button>Добавить</button>
        </form>
    `;
}

function commentCard(item) {
    return `
        <div class="comment">
            <b>${escapeHtml(item.author_name)}</b>
            <span>${labels[item.author_role]} · ${escapeHtml(item.created_at)}</span>
            <p>${escapeHtml(item.text)}</p>
        </div>
    `;
}

async function submitWork(event) {
    event.preventDefault();

    if (!validateForm(event.target)) {
        return;
    }

    const taskId = event.target.dataset.task;
    try {
        await api(`/api/tasks/${taskId}/submissions`, {method: 'POST', body: JSON.stringify(formData(event.target))});
    } catch (error) {
        showFormMessage(event.target, error.message);
        return;
    }

    showAlert('Работа отправлена');
    loadTask(taskId);
}

async function addComment(event) {
    event.preventDefault();

    if (!validateForm(event.target)) {
        return;
    }

    const taskId = event.target.dataset.task;
    try {
        await api(`/api/tasks/${taskId}/comments`, {method: 'POST', body: JSON.stringify(formData(event.target))});
    } catch (error) {
        showFormMessage(event.target, error.message);
        return;
    }

    showAlert('Комментарий добавлен');
    loadTask(taskId);
}

async function reviewSubmission(event) {
    event.preventDefault();

    if (!validateForm(event.target)) {
        return;
    }

    try {
        await api(`/api/submissions/${event.target.dataset.id}/review`, {method: 'PATCH', body: JSON.stringify(formData(event.target))});
    } catch (error) {
        showFormMessage(event.target, error.message);
        return;
    }

    showAlert('Проверка сохранена');
    route();
}

async function openTaskForm(task = null) {
    if (!state.groups.length) {
        await loadGroups();
    }

    if (!state.users.length) {
        await loadUsers(false);
    }

    const interns = state.users.filter((user) => user.role === 'intern');
    $('#internSelect').innerHTML = '<option value="">Не назначать</option>' + interns.map((user) => `<option value="${user.id}">${escapeHtml(user.name)}</option>`).join('');
    $('#groupSelect').innerHTML = '<option value="">Без группы</option>' + state.groups.map((group) => `<option value="${group.id}">${escapeHtml(group.name)}</option>`).join('');

    const form = $('#taskForm');
    form.reset();
    clearValidation(form);
    showAlert('');
    form.elements.id.value = task?.id || '';
    form.elements.title.value = task?.title || '';
    form.elements.description.value = task?.description || '';
    form.elements.assigned_to.value = task?.assigned_to || '';
    form.elements.group_id.value = task?.group_id || '';
    form.elements.status.value = task?.status || 'new';
    form.elements.priority.value = task?.priority || 'medium';
    form.elements.complexity.value = task?.complexity || 'junior';
    form.elements.deadline.value = task?.deadline || '';
    form.elements.tags.value = task?.tags || '';
    $('#taskFormTitle').textContent = task ? 'Редактирование задачи' : 'Новая задача';
    $('#taskDialog').showModal();
}

async function saveTask(event) {
    event.preventDefault();

    if (!validateForm(event.target)) {
        return;
    }

    const data = formData(event.target);
    data.assigned_to = data.assigned_to ? Number(data.assigned_to) : null;
    data.group_id = data.group_id ? Number(data.group_id) : null;
    data.deadline = data.deadline || null;
    const id = data.id;
    delete data.id;

    try {
        await api(id ? `/api/tasks/${id}` : '/api/tasks', {
            method: id ? 'PATCH' : 'POST',
            body: JSON.stringify(data)
        });
    } catch (error) {
        showFormMessage(event.target, error.message);
        return;
    }

    $('#taskDialog').close();
    showAlert('Задача сохранена');
    location.hash = '#tasks';
    loadTasks();
}

async function deleteTask(id) {
    if (!confirm('Удалить задачу?')) {
        return;
    }

    await api(`/api/tasks/${id}`, {method: 'DELETE'});
    showAlert('Задача удалена');
    location.hash = '#tasks';
}

async function loadGroups() {
    const data = await api('/api/groups');
    state.groups = data.data;
}

async function loadUsers(render = true) {
    if (!['admin', 'mentor'].includes(state.user.role)) {
        return;
    }

    const data = await api('/api/users');
    state.users = data.data;

    if (!render) {
        return;
    }

    $('#usersTable').innerHTML = state.users.map((user) => `
        <tr>
            <td>${escapeHtml(user.name)}</td>
            <td>${escapeHtml(user.email)}</td>
            <td>
                <select data-field="role" data-id="${user.id}">
                    ${['admin', 'mentor', 'intern'].map((role) => `<option value="${role}" ${user.role === role ? 'selected' : ''}>${labels[role]}</option>`).join('')}
                </select>
            </td>
            <td>${escapeHtml(user.group_name || '-')}</td>
            <td><input type="checkbox" data-field="is_blocked" data-id="${user.id}" ${user.is_blocked ? 'checked' : ''}></td>
            <td><button data-save-user="${user.id}">Сохранить</button></td>
        </tr>
    `).join('');

    $$('[data-save-user]').forEach((button) => button.addEventListener('click', saveUser));
}

async function saveUser(event) {
    const id = event.target.dataset.saveUser;
    const role = $(`[data-field="role"][data-id="${id}"]`).value;
    const isBlocked = $(`[data-field="is_blocked"][data-id="${id}"]`).checked;
    await api(`/api/users/${id}`, {
        method: 'PATCH',
        body: JSON.stringify({role, is_blocked: isBlocked})
    });
    showAlert('Пользователь обновлен');
    loadUsers();
}

async function downloadCsv(path, filename) {
    const response = await fetch(path, {
        headers: {
            Authorization: `Bearer ${state.access}`
        }
    });

    if (!response.ok) {
        showAlert('Не удалось скачать CSV', 'bad');
        return;
    }

    const blob = await response.blob();
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.download = filename;
    document.body.appendChild(link);
    link.click();
    link.remove();
    URL.revokeObjectURL(url);
}

bootstrap();
