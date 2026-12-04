/**
 * Smart Advisor Admin UI Interactions (v7.0.1 - Bilingual AR/EN)
 * Security rule: Never reads or caches stored server secrets; toggle/copy on secret inputs
 * operates strictly on newly typed unsaved administrator input or public non-secret URLs.
 */
(function () {
    'use strict';

    var I18N = window.SA_ADMIN_I18N || {};
    function tr(key, fallback) {
        return (I18N && typeof I18N[key] === 'string' && I18N[key].length > 0) ? I18N[key] : fallback;
    }

    function copyText(text, triggerBtn) {
        if (!text) return;
        var orig = triggerBtn ? triggerBtn.textContent : '';
        var markDone = function () {
            if (!triggerBtn) return;
            triggerBtn.textContent = tr('copied', '✅ تم النسخ');
            setTimeout(function () {
                triggerBtn.textContent = orig;
            }, 1600);
        };

        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).then(markDone).catch(function () {
                fallbackCopy(text, markDone);
            });
        } else {
            fallbackCopy(text, markDone);
        }
    }

    function fallbackCopy(text, onSuccess) {
        var ta = document.createElement('textarea');
        ta.value = text;
        ta.setAttribute('readonly', '');
        ta.style.position = 'fixed';
        ta.style.opacity = '0';
        document.body.appendChild(ta);
        ta.select();
        try {
            if (document.execCommand('copy') && onSuccess) {
                onSuccess();
            }
        } catch (err) {
            // ignore
        }
        document.body.removeChild(ta);
    }

    // 1. Unified Copy buttons (public values & unsaved input drafts)
    document.addEventListener('click', function (e) {
        var btn = e.target.closest('.sa-copy-btn, .sa-copy-draft-btn');
        if (!btn) return;

        var directText = btn.getAttribute('data-copy-text');
        if (directText) {
            copyText(directText, btn);
            return;
        }

        var targetId = btn.getAttribute('data-copy-target') || btn.getAttribute('data-target');
        var el = targetId ? document.getElementById(targetId) : null;
        if (!el) return;

        var val = (el.value !== undefined) ? el.value : el.textContent;
        if (!val) {
            var emptyMsg = btn.getAttribute('data-empty-msg');
            if (emptyMsg) {
                window.alert(emptyMsg);
            }
            return;
        }
        copyText(val, btn);
    });

    // 2. Secret input show/hide (only newly typed text — server never renders secrets)
    document.addEventListener('click', function (e) {
        var btn = e.target.closest('.sa-meta-toggle-secret');
        if (!btn) return;
        var targetId = btn.getAttribute('data-target');
        var input = targetId ? document.getElementById(targetId) : null;
        if (!input) return;
        var reveal = input.type === 'password';
        input.type = reveal ? 'text' : 'password';
        btn.textContent = reveal ? tr('hide', 'إخفاء') : tr('show', 'إظهار');
        btn.setAttribute('aria-pressed', reveal ? 'true' : 'false');
    });

    // 3. Generate strong Verify Token (client CSPRNG, not saved until form submit)
    document.addEventListener('click', function (e) {
        var genBtn = e.target.closest('#sa-meta-generate-verify-token');
        if (!genBtn) return;
        var verifyInput = document.getElementById('sa_meta_verify_token');
        if (!verifyInput) return;
        if (!window.crypto || !window.crypto.getRandomValues) {
            window.alert(tr('crypto_unsupported', 'المتصفح لا يدعم التوليد العشوائي الآمن.'));
            return;
        }
        var bytes = new Uint8Array(32);
        window.crypto.getRandomValues(bytes);
        var token = Array.prototype.map.call(bytes, function (b) {
            return b.toString(16).padStart(2, '0');
        }).join('');
        verifyInput.value = token;
        verifyInput.type = 'text';
        verifyInput.focus();
    });

    // 4. Copy typed Verify Token
    document.addEventListener('click', function (e) {
        var copyVerify = e.target.closest('#sa-meta-copy-verify-token');
        if (!copyVerify) return;
        var verifyInput = document.getElementById('sa_meta_verify_token');
        if (!verifyInput) return;
        if (!verifyInput.value) {
            window.alert(tr('verify_enter_first', 'أدخل أو ولّد الرمز أولاً. الرمز المحفوظ لا يُعرض تلقائياً.'));
            return;
        }
        copyText(verifyInput.value, copyVerify);
    });

    // 5. Change / Clear secret field coordination
    document.addEventListener('click', function (e) {
        var btn = e.target.closest('.sa-meta-change-secret');
        if (!btn) return;
        var targetId = btn.getAttribute('data-target');
        var inp = targetId ? document.getElementById(targetId) : null;
        if (!inp) return;
        var clr = document.querySelector('.sa-meta-clear-secret[data-target="' + targetId + '"]');
        if (clr) clr.checked = false;
        inp.placeholder = tr('secret_placeholder', 'أدخل القيمة الجديدة ثم اضغط حفظ الإعدادات...');
        inp.focus();
    });

    document.addEventListener('change', function (e) {
        var chk = e.target.closest('.sa-meta-clear-secret');
        if (!chk) return;
        var targetId = chk.getAttribute('data-target');
        var inp = targetId ? document.getElementById(targetId) : null;
        if (inp && chk.checked) {
            inp.value = '';
        }
    });

    // 6. Interactive Meta Connection Test (with double-click lock & structured card)
    var metaBtn = document.getElementById('sa_test_meta_btn');
    var metaRes = document.getElementById('sa_test_meta_result');
    var metaPanel = document.getElementById('sa_test_meta_panel') || document.getElementById('sa-meta-test-section');
    if (metaBtn && metaRes) {
        metaBtn.addEventListener('click', async function () {
            if (metaBtn.disabled) return;
            var nonce = metaBtn.getAttribute('data-nonce') || '';
            var endpoint = (typeof ajaxurl !== 'undefined') ? ajaxurl : metaBtn.getAttribute('data-ajaxurl');
            if (!endpoint) return;

            metaBtn.disabled = true;
            if (metaPanel) {
                metaPanel.classList.remove('is-success', 'is-error');
                metaPanel.classList.add('is-loading');
            }
            metaRes.textContent = tr('meta_testing', '⏳ جارٍ اختبار الاتصال بـ Meta Graph API (قراءة فقط)...');

            try {
                var res = await fetch(endpoint, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
                    body: new URLSearchParams({ action: 'sa_test_meta_connection', nonce: nonce })
                });
                var json = await res.json();
                var d = (json && json.data) ? json.data : {};

                if (json && json.success) {
                    if (metaPanel) {
                        metaPanel.classList.remove('is-loading', 'is-error');
                        metaPanel.classList.add('is-success');
                    }
                    metaRes.textContent = '✅ ' + (d.message || tr('meta_ok_fallback', 'تم الاتصال بنجاح'));
                } else {
                    if (metaPanel) {
                        metaPanel.classList.remove('is-loading', 'is-success');
                        metaPanel.classList.add('is-error');
                    }
                    metaRes.textContent = '❌ ' + (d.message || tr('meta_err_fallback', 'فشل الاتصال'));
                }

                // Update structured telemetry boxes safely via textContent
                var setTxt = function (id, val) {
                    var node = document.getElementById(id);
                    if (node) node.textContent = val || '—';
                };
                setTxt('sa_meta_kv_http', d.http_status ? ('HTTP ' + d.http_status) : '—');
                setTxt('sa_meta_kv_graph', d.graph_version || '—');
                setTxt('sa_meta_kv_name', d.verified_name || '—');
                setTxt('sa_meta_kv_phone', d.display_phone_number || '—');
                setTxt('sa_meta_kv_quality', d.quality_rating || '—');
                setTxt('sa_meta_kv_time', new Date().toLocaleTimeString(tr('locale', 'ar-EG')));
            } catch (err) {
                if (metaPanel) {
                    metaPanel.classList.remove('is-loading', 'is-success');
                    metaPanel.classList.add('is-error');
                }
                metaRes.textContent = '❌ ' + (err && err.message ? err.message : tr('server_err', 'تعذر الاتصال بالخادم'));
            } finally {
                metaBtn.disabled = false;
            }
        });
    }

    // 7. AI Provider Tests (Smart Advisor Settings)
    document.addEventListener('click', async function (e) {
        var btn = e.target.closest('.sa-test-btn');
        if (!btn || btn.disabled) return;
        var provider = btn.getAttribute('data-provider');
        var nonce = btn.getAttribute('data-nonce') || (window.SA_ADMIN_NONCES && window.SA_ADMIN_NONCES.testProvider) || '';
        var result = document.getElementById('sa-test-' + provider);
        var endpoint = (typeof ajaxurl !== 'undefined') ? ajaxurl : '';
        if (!result || !endpoint) return;

        btn.disabled = true;
        result.textContent = tr('ai_testing', '⏳ جارٍ الاختبار...');
        result.className = 'sa-test-result sa-badge sa-badge--primary';

        try {
            var res = await fetch(endpoint, {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
                body: new URLSearchParams({ action: 'sa_test_provider', provider: provider, nonce: nonce })
            });
            var data = await res.json();
            if (data && data.success) {
                result.textContent = '✅ ' + (data.data && data.data.message ? data.data.message : tr('ai_ok_fallback', 'يعمل'));
                result.className = 'sa-test-result sa-badge sa-badge--success';
            } else {
                result.textContent = '❌ ' + (data && data.data && data.data.message ? data.data.message : tr('ai_err_fallback', 'خطأ'));
                result.className = 'sa-test-result sa-badge sa-badge--danger';
            }
        } catch (err) {
            result.textContent = '❌ ' + (err && err.message ? err.message : tr('network_err', 'خطأ شبكة'));
            result.className = 'sa-test-result sa-badge sa-badge--danger';
        } finally {
            btn.disabled = false;
        }
    });

    // 8. Chat symbol quick presets
    document.addEventListener('click', function (e) {
        var preset = e.target.closest('.sa-symbol-preset');
        if (!preset) return;
        var symInput = document.getElementById('sa_symbol');
        if (symInput) {
            symInput.value = preset.getAttribute('data-val') || 'دردشة';
            symInput.focus();
        }
    });

    // 9. Customer Service quick-test questions & non-destructive preview
    document.addEventListener('click', function (e) {
        var chip = e.target.closest('.sa-cs-quick-q');
        if (!chip) return;
        var inp = document.getElementById('sa-cs-test-input');
        if (inp) {
            inp.value = chip.getAttribute('data-q') || chip.textContent || '';
            inp.focus();
        }
    });

    var csTestBtn = document.getElementById('sa-cs-test');
    if (csTestBtn) {
        csTestBtn.addEventListener('click', async function () {
            if (csTestBtn.disabled) return;
            var inp = document.getElementById('sa-cs-test-input');
            var status = document.getElementById('sa-cs-test-status');
            var out = document.getElementById('sa-cs-test-output');
            var q = inp ? inp.value.trim() : '';
            if (!q) {
                if (status) status.textContent = tr('cs_empty_q', 'اكتب سؤالاً للاختبار أولاً.');
                return;
            }
            var nonce = csTestBtn.getAttribute('data-nonce') || '';
            var endpoint = (typeof ajaxurl !== 'undefined') ? ajaxurl : '';
            if (!endpoint) return;

            csTestBtn.disabled = true;
            if (status) status.textContent = tr('cs_testing', '⏳ جارٍ الاختبار الداخلي الآمن...');
            if (out) out.style.display = 'none';

            try {
                var r = await fetch(endpoint, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
                    body: new URLSearchParams({ action: 'sa_test_customer_service', nonce: nonce, message: q })
                });
                var d = await r.json();
                if (!d || !d.success) {
                    throw new Error(d && d.data && d.data.message ? d.data.message : tr('cs_test_failed', 'تعذر الاختبار'));
                }
                if (out) {
                    out.textContent = d.data.reply || '';
                    out.style.display = 'block';
                }
                if (status) {
                    status.textContent = tr('cs_done_prefix', '✅ اكتمل الاختبار (المسار: ') + (d.data.path || 'customer_service') + tr('cs_done_suffix', ').');
                }
            } catch (err) {
                if (status) status.textContent = '❌ ' + (err && err.message ? err.message : tr('cs_test_failed', 'تعذر الاختبار'));
            } finally {
                csTestBtn.disabled = false;
            }
        });
    }

    // 10. Outbox / Inbox Details Drawer (XSS-safe textContent population)
    var modal = document.getElementById('sa-detail-modal');
    function closeDetailModal() {
        if (!modal) return;
        modal.classList.remove('is-open');
        modal.setAttribute('aria-hidden', 'true');
    }

    document.addEventListener('click', function (e) {
        var openBtn = e.target.closest('.sa-open-detail-btn');
        if (openBtn && modal) {
            var raw = openBtn.getAttribute('data-detail') || '{}';
            var info = {};
            try { info = JSON.parse(raw); } catch (err) { info = {}; }
            var setField = function (id, val) {
                var el = document.getElementById(id);
                if (el) el.textContent = (val !== undefined && val !== null && val !== '') ? String(val) : '—';
            };
            setField('sa-md-title', info.title || tr('modal_default_title', 'تفاصيل الرسالة'));
            setField('sa-md-id', info.id);
            setField('sa-md-direction', info.direction);
            setField('sa-md-status', info.status);
            setField('sa-md-phone', info.phone);
            setField('sa-md-msg-id', info.message_id);
            setField('sa-md-wamid', info.wamid);
            setField('sa-md-path', info.path);
            setField('sa-md-time', info.created_at);
            setField('sa-md-error', info.error);
            setField('sa-md-body', info.body);

            modal.classList.add('is-open');
            modal.setAttribute('aria-hidden', 'false');
            return;
        }

        if (e.target.closest('.sa-modal-close') || e.target === modal) {
            closeDetailModal();
        }
    });

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && modal && modal.classList.contains('is-open')) {
            closeDetailModal();
        }
    });

    // 11. Setup Wizard skip / reopen toggle (session-only UI preference)
    var wizardEl = document.getElementById('sa-setup-wizard');
    var wizardSkip = document.getElementById('sa-wizard-skip-btn');
    var wizardShow = document.getElementById('sa-wizard-show-btn');
    if (wizardEl) {
        try {
            if (window.sessionStorage && sessionStorage.getItem('sa_wizard_hidden') === '1') {
                wizardEl.style.display = 'none';
                if (wizardShow) wizardShow.style.display = 'inline-flex';
            }
        } catch (err) {}
        if (wizardSkip) {
            wizardSkip.addEventListener('click', function () {
                wizardEl.style.display = 'none';
                if (wizardShow) wizardShow.style.display = 'inline-flex';
                try { if (window.sessionStorage) sessionStorage.setItem('sa_wizard_hidden', '1'); } catch (err) {}
            });
        }
        if (wizardShow) {
            wizardShow.addEventListener('click', function () {
                wizardEl.style.display = 'block';
                wizardShow.style.display = 'none';
                try { if (window.sessionStorage) sessionStorage.removeItem('sa_wizard_hidden'); } catch (err) {}
            });
        }
    }
})();
