// The Agency Dashboard panel (More → Agency Dashboard): admin-only overview of
// all monitored client Lapis sites, with live check, check-all, add and remove.
export default function (lapis) {
    if (!lapis.can('settings')) {
        return;
    }

    const { api, h, t, toast } = lapis;
    const number = new Intl.NumberFormat(lapis.locale, { maximumFractionDigits: 1 });

    const DOT_COLORS = {
        ok: '#188038',
        warn: '#d97706',
        down: '#d93025',
        unknown: '#9ca3af',
    };

    const statusDot = (status) => {
        const dot = h('span', {
            'aria-hidden': 'true',
            class: `lp-agency-dot lp-agency-dot-${status}`,
        });
        dot.style.display = 'inline-block';
        dot.style.width = '9px';
        dot.style.height = '9px';
        dot.style.borderRadius = '50%';
        dot.style.marginRight = '6px';
        dot.style.verticalAlign = 'middle';
        dot.style.background = DOT_COLORS[status] ?? DOT_COLORS.unknown;

        return dot;
    };

    const formatUptime = (value) => (value === null || value === undefined ? '—' : `${number.format(value)}%`);
    const formatLatency = (value) => (value === null || value === undefined ? '—' : `${number.format(value)} ms`);

    lapis.registerPanel('agency-dashboard', {
        label: t('agency.title'),
        render(body) {
            let sites = [...(lapis.plugin('agency-dashboard')?.sites ?? [])];
            let busy = false;

            const kpiBox = h('div');
            const listBox = h('div');
            const errorBox = h('p', { class: 'lp-field-error', hidden: true });

            const setError = (message) => {
                errorBox.textContent = message ?? '';
                errorBox.hidden = !message;
            };

            const checkAllBtn = h('button', {
                class: 'lp-btn lp-btn-primary lp-btn-sm',
                type: 'button',
                onclick: async () => {
                    if (busy) return;
                    busy = true;
                    checkAllBtn.disabled = true;
                    checkAllBtn.textContent = t('agency.checking');
                    setError(null);
                    try {
                        const data = await api('agency/check-all', {});
                        sites = Array.isArray(data.sites) ? data.sites : sites;
                        toast(t('agency.checked_all_toast'));
                    } catch (error) {
                        toast(error.message, 'error');
                    } finally {
                        busy = false;
                        checkAllBtn.disabled = false;
                        checkAllBtn.textContent = t('agency.check_all');
                        renderView();
                    }
                },
            }, t('agency.check_all'));

            const checkOne = async (slug, button) => {
                if (busy) return;
                busy = true;
                button.disabled = true;
                button.textContent = t('agency.checking');
                setError(null);
                try {
                    const data = await api(`agency/sites/${encodeURIComponent(slug)}/check`, {});
                    if (data.site) {
                        sites = sites.map((item) => (item.slug === slug ? data.site : item));
                        toast(t('agency.checked_toast', { name: data.site.name }));
                    }
                } catch (error) {
                    toast(error.message, 'error');
                } finally {
                    busy = false;
                    renderView();
                }
            };

            const removeOne = async (site, button) => {
                if (busy) return;
                busy = true;
                button.disabled = true;
                setError(null);
                try {
                    await api(`agency/sites/${encodeURIComponent(site.slug)}/delete`, {});
                    sites = sites.filter((item) => item.slug !== site.slug);
                    toast(t('agency.removed_toast', { name: site.name }));
                } catch (error) {
                    toast(error.message, 'error');
                } finally {
                    busy = false;
                    renderView();
                }
            };

            const renderSummary = () => {
                const okCount = sites.filter((s) => s.last_status === 'ok').length;
                const warnCount = sites.filter((s) => s.last_status === 'warn').length;
                const downCount = sites.filter((s) => s.last_status === 'down').length;

                kpiBox.replaceChildren(
                    h('dl', { class: 'lp-stat-cards' },
                        h('div', { class: 'lp-stat-card' }, h('dt', {}, t('agency.total')), h('dd', {}, String(sites.length))),
                        h('div', { class: 'lp-stat-card' }, h('dt', {}, t('agency.healthy')), h('dd', {}, String(okCount))),
                        h('div', { class: 'lp-stat-card' }, h('dt', {}, t('agency.warnings')), h('dd', {}, String(warnCount))),
                        h('div', { class: 'lp-stat-card' }, h('dt', {}, t('agency.down')), h('dd', {}, String(downCount))),
                    ),
                );
            };

            const renderSites = () => {
                if (!sites.length) {
                    listBox.replaceChildren(h('p', { class: 'lp-empty' }, t('agency.empty')));
                    return;
                }

                const rows = sites.map((site) => {
                    const status = site.last_status ?? 'unknown';
                    const checkBtn = h('button', {
                        class: 'lp-btn lp-btn-secondary lp-btn-sm',
                        type: 'button',
                        onclick: () => checkOne(site.slug, checkBtn),
                    }, t('agency.check'));
                    const removeBtn = h('button', {
                        class: 'lp-btn lp-btn-danger lp-btn-sm',
                        type: 'button',
                        onclick: () => removeOne(site, removeBtn),
                    }, t('agency.remove'));

                    const metaParts = [];
                    if (site.php_version) metaParts.push(`PHP ${site.php_version}`);
                    if (site.last_backup_at) metaParts.push(`${t('agency.backup')}: ${site.last_backup_at}`);

                    return h('tr', {},
                        h('td', {},
                            h('span', { title: t(`agency.status_${status}`) },
                                statusDot(status),
                                t(`agency.status_${status}`),
                            ),
                        ),
                        h('td', {},
                            h('div', {}, h('strong', {}, site.name)),
                            h('div', {}, h('a', { href: site.url, target: '_blank', rel: 'noopener noreferrer' }, site.url)),
                            metaParts.length ? h('small', { class: 'lp-help' }, metaParts.join(' · ')) : null,
                            site.last_error ? h('div', { class: 'lp-field-error' }, site.last_error) : null,
                        ),
                        h('td', { class: 'lp-num' }, formatUptime(site.uptime)),
                        h('td', { class: 'lp-num' }, formatLatency(site.last_latency_ms)),
                        h('td', {}, site.lapis_version ?? '—'),
                        h('td', { class: 'lp-num' }, String(site.doctor_issues ?? 0)),
                        h('td', {}, h('div', { class: 'lp-action-row' }, checkBtn, removeBtn)),
                    );
                });

                listBox.replaceChildren(
                    h('table', { class: 'lp-table' },
                        h('thead', {}, h('tr', {},
                            h('th', { scope: 'col' }, t('agency.status')),
                            h('th', { scope: 'col' }, t('agency.site')),
                            h('th', { scope: 'col', class: 'lp-num' }, t('agency.uptime')),
                            h('th', { scope: 'col', class: 'lp-num' }, t('agency.latency')),
                            h('th', { scope: 'col' }, t('agency.version')),
                            h('th', { scope: 'col', class: 'lp-num' }, t('agency.issues')),
                            h('th', { scope: 'col' }, t('agency.actions')),
                        )),
                        h('tbody', {}, ...rows),
                    ),
                );
            };

            const renderView = () => {
                checkAllBtn.disabled = busy || sites.length === 0;
                renderSummary();
                renderSites();
            };

            const nameInput = h('input', {
                class: 'lp-input',
                id: 'lp-agency-name',
                type: 'text',
                required: true,
                placeholder: t('agency.site_name_placeholder'),
            });
            const urlInput = h('input', {
                class: 'lp-input',
                id: 'lp-agency-url',
                type: 'url',
                required: true,
                placeholder: t('agency.site_url_placeholder'),
            });
            const keyInput = h('input', {
                class: 'lp-input',
                id: 'lp-agency-key',
                type: 'password',
                autocomplete: 'off',
                placeholder: t('agency.api_key_placeholder'),
            });
            const addBtn = h('button', { class: 'lp-btn lp-btn-primary lp-btn-sm', type: 'submit' }, t('agency.add_button'));

            const addForm = h('form', {
                class: 'lp-account-form',
                onsubmit: async (event) => {
                    event.preventDefault();
                    if (busy) return;
                    busy = true;
                    addBtn.disabled = true;
                    setError(null);
                    try {
                        const data = await api('agency/sites', {
                            name: nameInput.value.trim(),
                            url: urlInput.value.trim(),
                            api_key: keyInput.value.trim(),
                        });
                        if (data.site) {
                            sites = [...sites, data.site].sort((a, b) => a.name.localeCompare(b.name));
                            toast(t('agency.added_toast', { name: data.site.name }));
                        }
                        nameInput.value = '';
                        urlInput.value = '';
                        keyInput.value = '';
                    } catch (error) {
                        setError(error.message);
                        toast(error.message, 'error');
                    } finally {
                        busy = false;
                        addBtn.disabled = false;
                        renderView();
                    }
                },
            },
                h('h3', { class: 'lp-group-title' }, t('agency.add_site')),
                errorBox,
                h('div', { class: 'lp-field' }, h('label', { class: 'lp-label', for: 'lp-agency-name' }, t('agency.site_name')), nameInput),
                h('div', { class: 'lp-field' }, h('label', { class: 'lp-label', for: 'lp-agency-url' }, t('agency.site_url')), urlInput),
                h('div', { class: 'lp-field' },
                    h('label', { class: 'lp-label', for: 'lp-agency-key' }, t('agency.api_key')),
                    keyInput,
                    h('p', { class: 'lp-help' }, t('agency.api_key_help')),
                ),
                h('div', { class: 'lp-action-row' }, addBtn),
            );

            renderView();

            body.append(
                h('div', { class: 'lp-action-row' }, checkAllBtn),
                kpiBox,
                listBox,
                addForm,
                h('p', { class: 'lp-help' }, t('agency.how')),
            );

            api('agency/sites')
                .then((data) => {
                    if (Array.isArray(data.sites)) {
                        sites = data.sites;
                        renderView();
                    }
                })
                .catch((error) => {
                    toast(error.message, 'error');
                });
        },
    });
}
