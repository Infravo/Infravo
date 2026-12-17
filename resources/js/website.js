const themeButton = document.querySelector('.theme');
const systemTheme = window.matchMedia('(prefers-color-scheme: dark)');

function setTheme(theme) {
    document.documentElement.dataset.theme = theme;
    themeButton.setAttribute('aria-pressed', String(theme === 'dark'));
}

function usePreferredTheme() {
    let theme;
    try {
        theme = localStorage.getItem('infravo-theme');
    } catch {
        // Storage can be disabled or unavailable for local files.
    }

    setTheme(theme === 'light' || theme === 'dark' ? theme : systemTheme.matches ? 'dark' : 'light');
}

usePreferredTheme();
systemTheme.addEventListener('change', usePreferredTheme);
themeButton.hidden = false;
themeButton.addEventListener('click', () => {
    const theme = document.documentElement.dataset.theme === 'dark' ? 'light' : 'dark';
    setTheme(theme);
    try {
        localStorage.setItem('infravo-theme', theme);
    } catch {
        // The current page still uses the selected theme.
    }
});

const menu = document.querySelector('.burger');
const navigation = document.querySelector('#nav');

function showMenu(open) {
    menu.setAttribute('aria-expanded', String(open));
    navigation.classList.toggle('open', open);
}

menu.hidden = false;
menu.addEventListener('click', (event) => {
    const opening = !navigation.classList.contains('open');
    showMenu(opening);
    if (opening && event.detail === 0) {
        navigation.querySelector('a').focus();
    }
});
document.querySelector('.topline').addEventListener('focusout', (event) => {
    if (!event.currentTarget.contains(event.relatedTarget)) {
        showMenu(false);
    }
});
document.addEventListener('click', (event) => {
    if (!menu.contains(event.target)) {
        showMenu(false);
    }
});
document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && navigation.classList.contains('open')) {
        showMenu(false);
        menu.focus();
    }
});

const questions = document.querySelectorAll('.question');

function selectExample(selected) {
    for (const question of questions) {
        const expanded = question === selected;
        question.setAttribute('aria-expanded', String(expanded));
        question.setAttribute('aria-disabled', String(expanded));

        for (const id of question.getAttribute('aria-controls').split(' ')) {
            document.getElementById(id).hidden = !expanded;
        }
    }
}

if (questions.length) {
    selectExample(questions[0]);
    questions.forEach((question) => question.addEventListener('click', () => selectExample(question)));
}

const dashboard = document.querySelector('#dashboard');
if (dashboard?.showModal) {
    const zoom = dashboard.querySelector('.zoom');
    const screen = dashboard.querySelector('.screen');

    document.querySelector('#open-dashboard').addEventListener('click', (event) => {
        if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) {
            return;
        }
        event.preventDefault();
        dashboard.showModal();
    });

    zoom.addEventListener('click', () => {
        zoom.setAttribute('aria-pressed', String(screen.classList.toggle('enlarged')));
    });
    dashboard.addEventListener('click', (event) => {
        if (event.target === dashboard) {
            dashboard.close();
        }
    });
}

const copyButton = document.querySelector('.copy-command');
if (copyButton) {
    const command = document.querySelector('#command');
    const feedback = document.querySelector('.command-info [role="status"]');
    let timeout;

    copyButton.hidden = false;
    copyButton.addEventListener('click', async () => {
        try {
            await navigator.clipboard.writeText(command.textContent);
            feedback.textContent = copyButton.dataset.success;
        } catch {
            const range = document.createRange();
            range.selectNodeContents(command);
            window.getSelection().removeAllRanges();
            window.getSelection().addRange(range);
            feedback.textContent = copyButton.dataset.error;
        }
        clearTimeout(timeout);
        timeout = setTimeout(() => {
            feedback.textContent = '';
        }, 4000);
    });
}
