/* PatchTracker front-end (jQuery) */
(function ($) {
    'use strict';

    var cfgEl = document.getElementById('pt-config');
    var CFG = cfgEl ? JSON.parse(cfgEl.textContent) : { strings: {} };

    function T(s) {
        return (CFG.strings && CFG.strings[s]) || s;
    }

    function toast(msg, isError) {
        var $t = $('#toast');
        if (!$t.length) {
            return;
        }
        $t.text(msg).toggleClass('error', !!isError).prop('hidden', false);
        clearTimeout($t.data('timer'));
        $t.data('timer', setTimeout(function () {
            $t.prop('hidden', true);
        }, 3000));
    }

    $.ajaxSetup({
        headers: { 'X-CSRF-Token': CFG.csrf || '', 'X-Requested-With': 'XMLHttpRequest' }
    });

    function ajaxError(xhr) {
        var msg = (xhr.responseJSON && xhr.responseJSON.error) || T('Något gick fel');
        toast(msg, true);
    }

    /* ---------- base64url helpers for WebAuthn ---------- */
    function b64uToBuf(s) {
        s = s.replace(/-/g, '+').replace(/_/g, '/');
        while (s.length % 4) {
            s += '=';
        }
        var bin = atob(s);
        var buf = new Uint8Array(bin.length);
        for (var i = 0; i < bin.length; i++) {
            buf[i] = bin.charCodeAt(i);
        }
        return buf.buffer;
    }

    function bufToB64u(buf) {
        var bytes = new Uint8Array(buf);
        var bin = '';
        for (var i = 0; i < bytes.length; i++) {
            bin += String.fromCharCode(bytes[i]);
        }
        return btoa(bin).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
    }

    function postJson(url, data, csrf) {
        return $.ajax({
            url: url,
            method: 'POST',
            contentType: 'application/json',
            data: JSON.stringify(data || {}),
            dataType: 'json',
            headers: csrf ? { 'X-CSRF-Token': csrf } : {}
        });
    }

    $(function () {
        /* ---------- Navigation ---------- */
        $('.dropdown-toggle').on('click', function (e) {
            e.stopPropagation();
            var $dd = $(this).closest('.dropdown');
            $('.dropdown').not($dd).removeClass('open');
            $dd.toggleClass('open');
        });
        $(document).on('click', function () {
            $('.dropdown').removeClass('open');
        });
        $('.nav-toggle').on('click', function () {
            $('.mainnav').toggleClass('open');
        });

        /* ---------- Modals ---------- */
        function closeModal($m) {
            $m.prop('hidden', true);
        }

        $(document).on('click', '[data-modal]', function () {
            var $m = $($(this).data('modal'));
            var fill = $(this).data('fill') || null;
            if ($(this).data('reset') || fill) {
                $m.find('form').each(function () {
                    this.reset();
                });
                $m.find('input[name="id"]').val('0');
            }
            if (fill) {
                $.each(fill, function (key, val) {
                    $m.find('[name="' + key + '"]').each(function () {
                        if (this.type === 'checkbox') {
                            this.checked = !!val;
                        } else {
                            $(this).val(val === null ? '' : val);
                        }
                    });
                    $m.find('[data-text="' + key + '"]').text(val);
                });
            }
            var id = parseInt($m.find('input[name="id"]').first().val() || '0', 10);
            $m.find('[data-show-if-id]').toggle(id > 0);
            $m.find('[data-show-if]').each(function () {
                var key = $(this).data('show-if');
                $(this).toggle(!fill || !!fill[key]);
            });
            $m.prop('hidden', false);
            $m.find('input:visible:not([type=hidden]):first').trigger('focus');
        });
        $(document).on('click', '[data-close]', function () {
            closeModal($(this).closest('.modal'));
        });
        $(document).on('mousedown', '.modal', function (e) {
            if (e.target === this) {
                closeModal($(this));
            }
        });
        $(document).on('keydown', function (e) {
            if (e.key === 'Escape') {
                closeModal($('.modal:not([hidden])'));
            }
        });

        $('.delete-item').on('click', function () {
            var $m = $(this).closest('.modal');
            var $f = $($(this).data('form'));
            $f.find('input[name="id"]').val($m.find('form:first input[name="id"]').val());
            if (confirm(T('Är du säker?'))) {
                $f.get(0).submit();
            }
        });

        /* ---------- Confirmations ---------- */
        $(document).on('submit', 'form.confirm-form', function (e) {
            if (!confirm($(this).data('confirm') || T('Är du säker?'))) {
                e.preventDefault();
            }
        });
        $(document).on('click', 'button[data-confirm]', function (e) {
            if (!confirm($(this).data('confirm'))) {
                e.preventDefault();
            }
        });

        /* ---------- Clickable rows ---------- */
        $(document).on('click', 'tr.clickable', function (e) {
            if ($(e.target).closest('a, button, input, form').length) {
                return;
            }
            window.location.href = $(this).data('href');
        });

        /* ---------- Table filter ---------- */
        $('.table-filter').on('input', function () {
            var q = $(this).val().toLowerCase();
            $($(this).data('table')).find('tbody tr').each(function () {
                $(this).toggle($(this).text().toLowerCase().indexOf(q) !== -1);
            });
        });

        /* ---------- Sortable tables ---------- */
        $('table.sortable th[data-sort]').on('click', function () {
            var $th = $(this);
            var idx = $th.index();
            var type = $th.data('sort');
            var asc = !$th.hasClass('sort-asc');
            var $tbody = $th.closest('table').find('tbody');
            var rows = $tbody.find('tr').get();
            function key(tr) {
                var $td = $(tr).children().eq(idx);
                var v = $td.attr('data-value');
                if (v === undefined) {
                    v = $td.text().trim();
                }
                if (type === 'ip') {
                    return v.split('.').map(function (p) {
                        return ('000' + p).slice(-3);
                    }).join('.');
                }
                return v.toLowerCase();
            }
            rows.sort(function (a, b) {
                var ka = key(a);
                var kb = key(b);
                return (ka < kb ? -1 : ka > kb ? 1 : 0) * (asc ? 1 : -1);
            });
            $th.closest('tr').find('th').removeClass('sort-asc sort-desc');
            $th.addClass(asc ? 'sort-asc' : 'sort-desc');
            $.each(rows, function (_, r) {
                $tbody.append(r);
            });
        });

        /* ---------- Server picker ---------- */
        $('.picker').each(function () {
            var $p = $(this);
            var $withServices = $p.find('.picker-with-services');

            function includeServices() {
                return !$withServices.length || $withServices.prop('checked');
            }

            function count() {
                var servers = $p.find('.pick-server:checked').length;
                var services = $p.find('.pick-service:checked').length;
                var text = servers + ' ' + T('servrar');
                if ($p.find('.pick-service').length) {
                    text += ' · ' + services + ' ' + T('tjänster');
                }
                $p.find('.picker-count').text(text);
            }

            function setGroup($groups, on) {
                $groups.find('.pick-server').prop('checked', on);
                if (!on || includeServices()) {
                    $groups.find('.pick-service').prop('checked', on);
                }
                count();
            }

            $p.find('.picker-filter').on('input', function () {
                var q = $(this).val().toLowerCase();
                $p.find('.picker-group').each(function () {
                    $(this).toggleClass('hidden', String($(this).data('search')).indexOf(q) === -1);
                });
            });
            $p.find('.picker-all').on('click', function () {
                setGroup($p.find('.picker-group:not(.hidden)'), true);
            });
            $p.find('.picker-none').on('click', function () {
                setGroup($p.find('.picker-group:not(.hidden)'), false);
            });
            $p.find('.picker-env').on('click', function () {
                var env = String($(this).data('env'));
                setGroup($p.find('.picker-group').filter(function () {
                    return String($(this).data('env')) === env;
                }), true);
            });
            // Ticking a server also ticks its services (when "incl. services" is on).
            $p.on('change', '.pick-server', function () {
                if (includeServices()) {
                    $(this).closest('.picker-group').find('.pick-service').prop('checked', this.checked);
                }
            });
            $p.on('change', 'input', count);
            count();
        });

        /* ---------- Schedule form ---------- */
        var $rec = $('#recurrence');
        function updateRec() {
            var v = $rec.val();
            $('[data-rec]').each(function () {
                $(this).toggle(String($(this).data('rec')).split(' ').indexOf(v) !== -1);
            });
            $('[data-rec-label]').each(function () {
                $(this).toggle(String($(this).data('rec-label')).split(' ').indexOf(v) !== -1);
            });
        }
        if ($rec.length) {
            $rec.on('change', updateRec);
            updateRec();
        }

        /* ---------- Checklist ---------- */
        function setProgress(done, total) {
            var pct = total ? Math.round(done / total * 100) : 0;
            var bar = document.getElementById('cl-progress');
            if (bar) {
                bar.style.width = pct + '%';
            }
            $('#cl-count').text(done + ' / ' + total);
        }
        var $prog = $('#cl-progress');
        if ($prog.length) {
            setProgress(parseInt($prog.data('done'), 10), parseInt($prog.data('total'), 10));
        }

        var $cl = $('#checklist');
        if ($cl.length && $cl.data('editable') === 1) {
            var api = $cl.data('api');
            $cl.on('change', '.item-check', function () {
                var $cb = $(this);
                var $tr = $cb.closest('tr');
                var done = $cb.prop('checked');
                $tr.addClass('saving');
                $cb.prop('disabled', true);
                $.post(api, { action: 'toggle_item', item: $tr.data('item'), done: done ? 1 : 0 }, null, 'json')
                    .done(function (r) {
                        $cb.prop('checked', r.done);
                        $tr.toggleClass('done', r.done);
                        $tr.find('.done-info').text(r.info || '');
                        setProgress(r.done_count, r.total);
                    })
                    .fail(function (xhr) {
                        $cb.prop('checked', !done);
                        ajaxError(xhr);
                    })
                    .always(function () {
                        $tr.removeClass('saving');
                        $cb.prop('disabled', false);
                    });
            });
            $cl.on('change', '.item-note', function () {
                var $in = $(this);
                $.post(api, { action: 'item_note', item: $in.closest('tr').data('item'), note: $in.val() }, null, 'json')
                    .done(function () {
                        toast(T('Sparat'));
                    })
                    .fail(ajaxError);
            });
        }

        /* ---------- Entra group map ---------- */
        $('#group-map-add').on('click', function () {
            var $tbody = $('#group-map tbody');
            var $row = $tbody.find('tr:last').clone();
            $row.find('input').val('');
            $tbody.append($row);
        });
        $('#group-map').on('click', '.row-remove', function () {
            var $tbody = $(this).closest('tbody');
            if ($tbody.find('tr').length > 1) {
                $(this).closest('tr').remove();
            } else {
                $(this).closest('tr').find('input').val('');
            }
        });

        /* ---------- Copy on click ---------- */
        $('code.copy').on('click', function () {
            if (navigator.clipboard) {
                navigator.clipboard.writeText($(this).text());
                toast(T('Sparat'));
            }
        });

        /* ---------- Passkeys ---------- */
        var hasWebAuthn = !!(window.PublicKeyCredential && navigator.credentials);

        $('#passkey-register').on('click', function () {
            var $b = $(this);
            if (!hasWebAuthn) {
                toast(T('Passkeys stöds inte av den här webbläsaren.'), true);
                return;
            }
            var name = prompt(T('Namn på passkey'), 'Passkey');
            if (name === null) {
                return;
            }
            $b.prop('disabled', true);
            postJson($b.data('options'), {}).then(function (r) {
                var o = r.options;
                o.challenge = b64uToBuf(o.challenge);
                o.user.id = b64uToBuf(o.user.id);
                o.excludeCredentials = (o.excludeCredentials || []).map(function (c) {
                    return { type: c.type, id: b64uToBuf(c.id) };
                });
                return navigator.credentials.create({ publicKey: o });
            }).then(function (cred) {
                return postJson($b.data('verify'), {
                    name: name,
                    id: cred.id,
                    clientDataJSON: bufToB64u(cred.response.clientDataJSON),
                    attestationObject: bufToB64u(cred.response.attestationObject)
                });
            }).then(function () {
                toast(T('Passkey registrerad'));
                window.location.reload();
            }, function (err) {
                $b.prop('disabled', false);
                if (err && err.responseJSON) {
                    ajaxError(err);
                } else if (err && err.name !== 'NotAllowedError') {
                    toast(T('Något gick fel') + ': ' + (err.message || err), true);
                }
            });
        });

        $('#passkey-login').on('click', function () {
            var $b = $(this);
            var $err = $('#passkey-error');
            var csrf = $b.data('csrf');
            $err.prop('hidden', true);
            if (!hasWebAuthn) {
                $err.text(T('Passkeys stöds inte av den här webbläsaren.')).prop('hidden', false);
                return;
            }
            $b.prop('disabled', true);
            postJson($b.data('options'), {}, csrf).then(function (r) {
                var o = r.options;
                o.challenge = b64uToBuf(o.challenge);
                return navigator.credentials.get({ publicKey: o });
            }).then(function (cred) {
                return postJson($b.data('verify'), {
                    id: cred.id,
                    clientDataJSON: bufToB64u(cred.response.clientDataJSON),
                    authenticatorData: bufToB64u(cred.response.authenticatorData),
                    signature: bufToB64u(cred.response.signature),
                    userHandle: cred.response.userHandle ? bufToB64u(cred.response.userHandle) : ''
                }, csrf);
            }).then(function (r) {
                window.location.href = r.redirect;
            }, function (err) {
                $b.prop('disabled', false);
                var msg = err && err.responseJSON ? err.responseJSON.error : null;
                if (!msg && err && err.name !== 'NotAllowedError') {
                    msg = T('Något gick fel');
                }
                if (msg) {
                    $err.text(msg).prop('hidden', false);
                }
            });
        });
    });
})(jQuery);
