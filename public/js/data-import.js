/*
 * Catlyn Data Import – template list, template editor, preview and run log.
 * Plain JavaScript, no build step. Talks to the JSON API under /admin/catlyn/data-import/api.
 */
(function () {
    "use strict";

    var cfg = JSON.parse(document.getElementById("cdi-config").textContent);
    var TABS = [
        ["source", "Source"], ["mappings", "Mappings"], ["resolver", "Resolver"], ["processing", "Processing"],
        ["schedule", "Schedule"], ["runs", "Runs and log"], ["permissions", "Permissions"]
    ];
    var state = {
        meta: null, templates: [], search: "",
        current: null,      // {template, runs}
        draft: null,        // editable copy of the current template
        dirty: false,
        tab: "source",
        classInfo: {},      // class name -> {fields, stores} (or a promise while loading)
        preview: null,      // {headers, rows, sheets}
        dryRun: null,       // {problems, rows}
        uploading: false,
        run: null,          // run shown in the log: {run, rows, hasFile}
        runFilter: "refused",
        collapsed: {}
    };
    var pollTimer = null;

    // ----------------------------------------------------------------------------------------------- helpers

    function h(tag, attrs) {
        var el = document.createElement(tag);
        attrs = attrs || {};
        Object.keys(attrs).forEach(function (key) {
            var value = attrs[key];
            if (value === null || value === undefined || value === false) {
                return;
            }
            if (key === "class") {
                el.className = value;
            } else if (key === "text") {
                el.textContent = value;
            } else if (key.indexOf("on") === 0 && typeof value === "function") {
                el.addEventListener(key.slice(2), value);
            } else if (key === "value") {
                el.value = value;
                if (tag === "input") {
                    el.setAttribute("value", value);
                }
            } else if (key === "checked" || key === "disabled" || key === "selected" || key === "multiple") {
                el[key] = !!value;
            } else {
                el.setAttribute(key, value === true ? "" : value);
            }
        });
        for (var i = 2; i < arguments.length; i++) {
            append(el, arguments[i]);
        }
        return el;
    }

    function append(el, child) {
        if (child === null || child === undefined || child === false) {
            return;
        }
        if (Array.isArray(child)) {
            child.forEach(function (c) { append(el, c); });
        } else if (child instanceof Node) {
            el.appendChild(child);
        } else {
            el.appendChild(document.createTextNode(String(child)));
        }
    }

    function clone(value) {
        return JSON.parse(JSON.stringify(value));
    }

    function api(method, path, body, isForm) {
        var headers = {"Accept": "application/json"};
        if (method !== "GET") {
            headers["X-Catlyn-Csrf"] = cfg.csrf;
            if (cfg.adminCsrf) {
                headers["X-catlyn-csrf-token"] = cfg.adminCsrf;
            }
        }
        if (body !== undefined && !isForm) {
            headers["Content-Type"] = "application/json";
            body = JSON.stringify(body);
        }
        return fetch(cfg.api + path, {method: method, headers: headers, body: body, credentials: "same-origin"})
            .then(function (response) {
                return response.json().catch(function () { return {}; }).then(function (data) {
                    if (!response.ok) {
                        var error = new Error(data.error || ("The server answered " + response.status + "."));
                        error.problems = data.problems || [];
                        throw error;
                    }
                    return data;
                });
            });
    }

    function toast(message, isError) {
        var box = document.getElementById("cdi-toast");
        var item = h("div", {class: "cdi-toast__item" + (isError ? " cdi-toast__item--error" : ""), text: message});
        box.appendChild(item);
        setTimeout(function () { item.remove(); }, isError ? 8000 : 3500);
    }

    function fail(error) {
        var text = error.message || String(error);
        if (error.problems && error.problems.length) {
            text += " " + error.problems.join(" ");
        }
        toast(text, true);
    }

    function date(ts) {
        if (!ts) {
            return "";
        }
        var d = new Date(ts * 1000);
        return d.toLocaleDateString() + " " + d.toLocaleTimeString([], {hour: "2-digit", minute: "2-digit"});
    }

    function badge(text, kind) {
        return h("span", {class: "cdi-badge cdi-badge--" + (kind || text), text: text});
    }

    function field(label, control, help) {
        return h("div", {class: "cdi-field"}, h("label", {class: "cdi-field__wrap"}, h("span", {class: "cdi-field__label", text: label}), control), help ? h("span", {class: "cdi-field__help", text: help}) : null);
    }

    function select(options, value, onchange, attrs) {
        var el = h("select", Object.assign({class: "cdi-select", onchange: function () { onchange(el.value); }}, attrs || {}));
        options.forEach(function (o) {
            var opt = typeof o === "object" ? o : {value: o, label: o};
            el.appendChild(h("option", {value: String(opt.value), selected: String(opt.value) === String(value === null || value === undefined ? "" : value), text: opt.label}));
        });
        return el;
    }

    function input(value, onchange, attrs) {
        var el = h("input", Object.assign({class: "cdi-input", value: value === null || value === undefined ? "" : String(value)}, attrs || {}));
        el.addEventListener("input", function () { onchange(el.value); });
        return el;
    }

    var datalistSeq = 0;
    /** A text input with suggestions. options may be a function: it is asked again whenever the input gets focus. */
    function combo(value, options, onchange, placeholder) {
        var id = "cdi-dl-" + (++datalistSeq);
        var list = h("datalist", {id: id});
        var fill = function () {
            list.innerHTML = "";
            (typeof options === "function" ? options() : options).forEach(function (o) {
                var opt = typeof o === "object" ? o : {value: o, label: o};
                list.appendChild(h("option", {value: String(opt.value), label: opt.label && opt.label !== opt.value ? opt.label : null}));
            });
        };
        fill();
        var el = input(value, onchange, {list: id, placeholder: placeholder || ""});
        el.addEventListener("focus", fill);
        return h("span", {}, el, list);
    }

    function checkbox(label, checked, onchange) {
        var box = h("input", {type: "checkbox", checked: checked, onchange: function () { onchange(box.checked); }});
        return h("label", {class: "cdi-check"}, box, label);
    }

    function markDirty() {
        if (!state.dirty) {
            state.dirty = true;
            var flag = document.getElementById("cdi-dirty");
            if (flag) {
                flag.textContent = "Unsaved changes";
            }
            var save = document.getElementById("cdi-save");
            if (save) {
                save.disabled = false;
            }
        }
    }

    function confirmLeave() {
        return !state.dirty || window.confirm("The template has unsaved changes. Leave without saving?");
    }

    // ----------------------------------------------------------------------------------------------- data

    function loadList() {
        return api("GET", "/templates").then(function (data) {
            state.templates = data.templates;
            renderList();
        });
    }

    function classInfo(name) {
        if (!name) {
            return null;
        }
        var info = state.classInfo[name];
        if (info && !info.then) {
            return info;
        }
        if (!info) {
            state.classInfo[name] = api("GET", "/classes/" + encodeURIComponent(name)).then(function (data) {
                state.classInfo[name] = data;
                renderTab();
            }).catch(function (e) {
                state.classInfo[name] = {fields: [], stores: {}};
                fail(e);
            });
        }
        return null;
    }

    function openTemplate(id, tab) {
        if (state.current && state.current.template.id === id && !tab) {
            return;
        }
        if (!confirmLeave()) {
            return;
        }
        stopPolling();
        api("GET", "/templates/" + id).then(function (data) {
            setCurrent(data);
            state.tab = tab || "source";
            state.preview = null;
            state.dryRun = null;
            state.run = null;
            renderList();
            renderEditor();
            if (data.template.config.source.hasUpload || data.template.config.source.type !== "upload") {
                loadPreview(true);
            }
        }).catch(fail);
    }
    window.catlynDataImportOpen = function (id) { openTemplate(Number(id)); };

    function setCurrent(data) {
        normalize(data.template.config);
        state.current = data;
        state.draft = clone(data.template);
        state.dirty = false;
    }

    // PHP sends empty settings as [], the editor needs objects to fill in
    function obj(value) {
        return value && typeof value === "object" && !Array.isArray(value) ? value : {};
    }

    function normalize(config) {
        config.resolver.match.settings = obj(config.resolver.match.settings);
        config.resolver.folder = obj(config.resolver.folder);
        config.resolver.key = obj(config.resolver.key);
        config.mappings.forEach(function (m) {
            m.target = obj(m.target);
            m.target.settings = obj(m.target.settings);
            m.operators.forEach(function (o) { o.settings = obj(o.settings); });
        });
        config.permissions = obj(config.permissions);
        config.permissions.users = config.permissions.users || [];
        config.permissions.roles = config.permissions.roles || [];
    }

    function payload() {
        var d = state.draft;
        return {name: d.name, group: d.group, description: d.description, className: d.className, active: d.active, config: d.config};
    }

    function save() {
        return api("PUT", "/templates/" + state.draft.id, payload()).then(function (data) {
            var tab = state.tab;
            setCurrent(data);
            state.tab = tab;
            toast("Template saved.");
            loadList();
            renderEditor();
            return data;
        }).catch(function (e) {
            fail(e);
            throw e;
        });
    }

    function loadPreview(quiet) {
        if (!state.draft) {
            return Promise.resolve();
        }
        return api("POST", "/templates/" + state.draft.id + "/preview", {config: state.draft.config, rows: 10}).then(function (data) {
            state.preview = data;
            renderTab();
        }).catch(function (e) {
            state.preview = {error: e.message, headers: [], rows: [], sheets: []};
            if (!quiet) {
                fail(e);
            }
            renderTab();
        });
    }

    function upload(file) {
        var form = new FormData();
        form.append("file", file);
        state.uploading = file.name;
        renderTab();
        api("POST", "/templates/" + state.draft.id + "/upload", form, true).then(function (data) {
            // the server stored the file and wrote it into the template; unsaved edits of the editor stay as they are
            state.uploading = false;
            var source = data.template.config.source;
            ["uploadedName", "uploadedAt", "hasUpload", "format"].forEach(function (k) {
                state.draft.config.source[k] = source[k];
                state.current.template.config.source[k] = source[k];
            });
            state.preview = data.preview;
            toast("File uploaded: " + source.uploadedName);
            loadList();
            renderTab();
        }).catch(function (e) {
            state.uploading = false;
            fail(e);
            renderTab();
        });
    }

    function dryRun() {
        var button = document.getElementById("cdi-dry");
        if (button) {
            button.disabled = true;
            button.textContent = "Checking…";
        }
        api("POST", "/templates/" + state.draft.id + "/dry-run", {config: state.draft.config, rows: 20}).then(function (data) {
            state.dryRun = data;
            renderTab();
        }).catch(function (e) {
            fail(e);
            renderTab();
        });
    }

    function startRun(options) {
        var go = function () {
            return api("POST", "/templates/" + state.draft.id + "/run", options).then(function (data) {
                toast((options.dryRun ? "Dry run" : "Import") + " started.");
                state.tab = "runs";
                showRun(data.run.id);
                refreshRuns();
            }).catch(fail);
        };
        if (state.dirty && cfg.canManage) {
            save().then(go);
        } else {
            go();
        }
    }

    function refreshRuns() {
        if (!state.draft) {
            return;
        }
        api("GET", "/templates/" + state.draft.id + "/runs").then(function (data) {
            state.current.runs = data.runs;
            if (state.tab === "runs") {
                renderTab();
            }
        });
    }

    function showRun(id) {
        var filter = state.runFilter === "all" ? "" : state.runFilter;
        api("GET", "/runs/" + id + "?limit=500&outcome=" + encodeURIComponent(filter)).then(function (data) {
            state.run = data;
            renderTab();
            var active = data.run.status === "preparing" || data.run.status === "running";
            stopPolling();
            if (active) {
                pollTimer = setTimeout(function () {
                    if (state.run && state.run.run.id === id) {
                        showRun(id);
                        refreshRuns();
                    }
                }, 2000);
            } else {
                loadList();
            }
        }).catch(fail);
    }

    function stopPolling() {
        if (pollTimer) {
            clearTimeout(pollTimer);
            pollTimer = null;
        }
    }

    // ----------------------------------------------------------------------------------------------- template list

    function renderSideActions() {
        var box = document.getElementById("cdi-side-actions");
        box.innerHTML = "";
        if (!cfg.canManage) {
            return;
        }
        var file = h("input", {type: "file", accept: ".json,application/json", class: "cdi-sr", onchange: function () {
            if (!file.files[0]) {
                return;
            }
            var form = new FormData();
            form.append("file", file.files[0]);
            api("POST", "/templates/import", form, true).then(function (data) {
                toast("Template imported: " + data.template.name);
                loadList().then(function () { openTemplate(data.template.id); });
            }).catch(fail);
            file.value = "";
        }});
        append(box, [
            h("button", {class: "cdi-btn cdi-btn--primary", type: "button", onclick: newTemplate, text: "New template"}),
            h("button", {class: "cdi-btn", type: "button", onclick: function () { file.click(); }, text: "Import JSON"}),
            file
        ]);
    }

    function renderList() {
        var list = document.getElementById("cdi-list");
        list.innerHTML = "";
        var q = state.search.toLowerCase();
        var items = state.templates.filter(function (t) {
            return !q || (t.name + " " + t.group + " " + t.className).toLowerCase().indexOf(q) >= 0;
        });
        if (!items.length) {
            list.appendChild(h("p", {class: "cdi-list__empty", text: state.templates.length ? "No template matches." : "No templates yet."}));
            return;
        }
        var group = null;
        items.forEach(function (t) {
            if (t.group !== group) {
                group = t.group;
                list.appendChild(h("div", {class: "cdi-list__group", text: group || "No group"}));
            }
            var last = t.lastRun;
            list.appendChild(h("button", {
                    type: "button", class: "cdi-list__item", "aria-current": state.current && state.current.template.id === t.id ? "true" : "false",
                    onclick: function () { openTemplate(t.id); }
                },
                h("span", {class: "cdi-list__name"}, t.name, !t.active ? badge("inactive", "inactive") : null, t.cron ? h("span", {title: "Scheduled: " + t.cron, text: "⏱"}) : null),
                h("span", {class: "cdi-list__meta"},
                    t.className,
                    last ? [" · ", badge(last.status), last.status === "running" ? Math.round(last.progress) + "%" : "+" + last.created + " ~" + last.updated + (last.refused ? " !" + last.refused : ""), h("span", {text: date(last.startedAt)})] : " · never run"
                )
            ));
        });
    }

    function newTemplate() {
        if (!confirmLeave()) {
            return;
        }
        var classes = state.meta.classes;
        var dialog = h("dialog", {class: "cdi-dialog"});
        var data = {name: "", className: classes.length ? classes[0].name : "", group: ""};
        append(dialog, h("form", {method: "dialog", onsubmit: function (e) {
                e.preventDefault();
                api("POST", "/templates", {name: data.name, className: data.className, group: data.group, config: {}}).then(function (created) {
                    dialog.close();
                    dialog.remove();
                    state.dirty = false;
                    loadList().then(function () { openTemplate(created.template.id); });
                }).catch(fail);
            }},
            h("div", {class: "cdi-dialog__body"},
                h("h2", {text: "New import template"}),
                field("Name", input("", function (v) { data.name = v; }, {required: true, autofocus: true, placeholder: "e.g. Supplier ACME products"})),
                field("Class of the objects", select(classes.map(function (c) { return {value: c.name, label: c.title === c.name ? c.name : c.title + " (" + c.name + ")"}; }), data.className, function (v) { data.className = v; })),
                field("Group", input("", function (v) { data.group = v; }, {placeholder: "e.g. Supplier imports"}), "Templates are listed by group.")
            ),
            h("div", {class: "cdi-dialog__foot"},
                h("button", {class: "cdi-btn", type: "button", onclick: function () { dialog.close(); dialog.remove(); }, text: "Cancel"}),
                h("button", {class: "cdi-btn cdi-btn--primary", type: "submit", text: "Create"})
            )
        ));
        document.body.appendChild(dialog);
        dialog.showModal();
    }

    // ----------------------------------------------------------------------------------------------- editor

    function renderWelcome() {
        var main = document.getElementById("cdi-main");
        main.innerHTML = "";
        main.removeAttribute("aria-busy");
        main.appendChild(h("div", {class: "cdi-empty"},
            h("h2", {text: "Import files with templates"}),
            h("p", {text: "A template maps the columns of a file to the fields of a class once. Every later file in the same format is imported with it."}),
            h("ol", {class: "cdi-steps"},
                h("li", {text: "Create a template and choose the class (New template)."}),
                h("li", {text: "Source: upload an example file (xlsx, csv or json)."}),
                h("li", {text: "Mappings: map the columns to fields, Classification Store keys, relations or images. Preview shows what would happen."}),
                h("li", {text: "Resolver: choose the column that finds existing objects (e.g. the SKU)."}),
                h("li", {text: "Save, then Start import. The Runs tab shows progress and every refused row with its reason."})
            ),
            cfg.canManage ? h("p", {style: "margin-top:16px"}, h("button", {class: "cdi-btn cdi-btn--primary", type: "button", onclick: newTemplate, text: "New template"})) : null
        ));
    }

    function renderEditor() {
        var main = document.getElementById("cdi-main");
        main.innerHTML = "";
        main.removeAttribute("aria-busy");
        if (!state.draft) {
            renderWelcome();
            return;
        }
        var d = state.draft;
        var manage = cfg.canManage;
        var problems = state.current.template.problems || [];

        var head = h("div", {class: "cdi-head"},
            h("div", {class: "cdi-head__title"},
                manage ? input(d.name, function (v) { d.name = v; markDirty(); }, {class: "cdi-input cdi-head__name", "aria-label": "Template name"}) : h("h2", {class: "cdi-head__name", text: d.name}),
                h("div", {class: "cdi-row"},
                    manage ? select((state.meta.classes.some(function (c) { return c.name === d.className; }) ? [] : [{value: d.className, label: d.className ? "Class: " + d.className + " (not found)" : "Choose a class"}]).concat(state.meta.classes.map(function (c) { return {value: c.name, label: "Class: " + c.name}; })), d.className, function (v) { d.className = v; markDirty(); renderTab(); }, {style: "width:auto", "aria-label": "Class"}) : badge(d.className, "class"),
                    manage ? input(d.group, function (v) { d.group = v; markDirty(); }, {placeholder: "Group", style: "width:180px", "aria-label": "Group"}) : null,
                    manage ? checkbox("Active", d.active, function (v) { d.active = v; markDirty(); }) : null,
                    h("span", {id: "cdi-dirty", class: "cdi-dirty", text: state.dirty ? "Unsaved changes" : ""})
                )
            ),
            h("div", {class: "cdi-head__actions"},
                manage ? h("button", {id: "cdi-save", class: "cdi-btn cdi-btn--primary", type: "button", disabled: !state.dirty, onclick: function () { save(); }, text: "Save"}) : null,
                state.current.template.canRun ? h("button", {class: "cdi-btn cdi-btn--primary", type: "button", onclick: runDialog, text: "Start import…"}) : null,
                h("a", {class: "cdi-btn", href: cfg.api + "/templates/" + d.id + "/sheet", text: "Excel sheet", title: "An Excel file with the template's columns, dropdowns and instructions"}),
                manage ? h("button", {class: "cdi-btn", type: "button", text: "Copy", onclick: function () {
                    api("POST", "/templates/" + d.id + "/copy", {}).then(function (data) {
                        toast("Copied as " + data.template.name + ".");
                        state.dirty = false;
                        loadList().then(function () { openTemplate(data.template.id); });
                    }).catch(fail);
                }}) : null,
                manage ? h("a", {class: "cdi-btn", href: cfg.api + "/templates/" + d.id + "/export", text: "Export"}) : null,
                manage ? h("button", {class: "cdi-btn cdi-btn--danger", type: "button", text: "Delete", onclick: function () {
                    if (!window.confirm("Delete the template \"" + d.name + "\"? Imported objects stay.")) {
                        return;
                    }
                    api("DELETE", "/templates/" + d.id).then(function () {
                        state.current = null;
                        state.draft = null;
                        state.dirty = false;
                        toast("Template deleted.");
                        loadList();
                        renderEditor();
                    }).catch(fail);
                }}) : null
            )
        );
        main.appendChild(head);
        if (manage) {
            main.appendChild(h("div", {style: "margin-top:-4px"}, input(d.description, function (v) { d.description = v; markDirty(); }, {placeholder: "Description (shown in the list and the Excel sheet)", "aria-label": "Description"})));
        }
        var notes = (d.config.notes || []).filter(function (n) { return typeof n === "string" && n !== ""; });
        if (notes.length) {
            main.appendChild(h("div", {class: "cdi-callout cdi-callout--info", "data-cdi": "notes"},
                h("b", {text: "Notes from the migration (check these, then dismiss):"}),
                h("ul", {}, notes.map(function (n) { return h("li", {text: n}); })),
                manage ? h("button", {class: "cdi-btn cdi-btn--small", style: "margin-top:8px", type: "button", text: "Dismiss notes", onclick: function () { d.config.notes = []; markDirty(); renderEditor(); }}) : null
            ));
        }
        if (problems.length) {
            main.appendChild(h("div", {class: "cdi-callout cdi-callout--warning"}, h("b", {text: "Before this template can import:"}), h("ul", {}, problems.map(function (p) { return h("li", {text: p}); }))));
        }

        var tabs = h("div", {class: "cdi-tabs", role: "tablist"});
        TABS.forEach(function (t) {
            var count = t[0] === "mappings" ? d.config.mappings.length : (t[0] === "runs" ? state.current.runs.length : null);
            tabs.appendChild(h("button", {type: "button", role: "tab", class: "cdi-tab", "aria-selected": state.tab === t[0] ? "true" : "false", onclick: function () {
                state.tab = t[0];
                renderEditor();
                if (t[0] === "runs" && !state.run && state.current.runs.length) {
                    showRun(state.current.runs[0].id);
                }
            }}, t[1], count !== null ? h("span", {class: "cdi-tab__count", text: count}) : null));
        });
        main.appendChild(tabs);
        main.appendChild(h("div", {id: "cdi-tab"}));
        renderTab();
    }

    function renderTab() {
        var box = document.getElementById("cdi-tab");
        if (!box || !state.draft) {
            return;
        }
        box.innerHTML = "";
        var render = {
            source: tabSource, mappings: tabMappings, resolver: tabResolver, processing: tabProcessing,
            schedule: tabSchedule, runs: tabRuns, permissions: tabPermissions
        }[state.tab];
        var scroll = document.getElementById("cdi-main").scrollTop;
        append(box, render());
        document.getElementById("cdi-main").scrollTop = scroll;
        var tabCounts = document.querySelectorAll(".cdi-tab__count");
        if (tabCounts[0]) {
            tabCounts[0].textContent = state.draft.config.mappings.length;
        }
    }

    function headers() {
        var list = state.preview && state.preview.headers ? state.preview.headers.slice() : [];
        state.draft.config.mappings.forEach(function (m) {
            m.columns.forEach(function (c) {
                if (typeof c === "string" && list.indexOf(c) < 0) {
                    list.push(c);
                }
            });
        });
        return list;
    }

    // ---- Source

    function tabSource() {
        var s = state.draft.config.source;
        var manage = cfg.canManage;
        var change = function (key) {
            return function (v) { s[key] = v; markDirty(); };
        };
        var changeAndPreview = function (key, number) {
            return function (v) {
                s[key] = number ? Number(v) : v;
                markDirty();
                clearTimeout(changeAndPreview.t);
                changeAndPreview.t = setTimeout(function () { loadPreview(false); }, 500);
            };
        };

        var where = h("div", {class: "cdi-card"},
            h("h3", {class: "cdi-card__title", text: "Where the file comes from"}),
            manage ? h("div", {class: "cdi-row", style: "margin-bottom:12px"},
                [["upload", "Uploaded file"], ["path", "File on the server"], ["url", "Web address (URL)"]].map(function (o) {
                    var radio = h("input", {type: "radio", name: "cdi-source-type", checked: s.type === o[0], onchange: function () { s.type = o[0]; markDirty(); renderTab(); }});
                    return h("label", {class: "cdi-check", style: "margin-right:12px"}, radio, o[1]);
                })) : null,
            s.type === "upload" ? uploadBox(s) : null,
            s.type === "path" ? field("Path", input(s.path, change("path"), {placeholder: ((cfg.sourceDirs || [])[0] || "var/import") + "/products.xlsx or " + ((cfg.sourceDirs || [])[0] || "var/import") + "/*.csv", disabled: !manage}), (cfg.sourceDirs && cfg.sourceDirs.length ? "Only files in " + cfg.sourceDirs.join(", ") + ". " : "Files on the server are turned off here (setting catlyn_data_import.source_dirs). ") + "Absolute, or relative to the project. With * the newest matching file is used.") : null,
            s.type === "url" ? field("URL", input(s.url, change("url"), {placeholder: "https://example.com/feed.csv", disabled: !manage}), "Downloaded at the start of every run.") : null
        );

        var sheetOptions = state.preview && state.preview.sheets && state.preview.sheets.length ? [{value: "", label: "First sheet"}].concat(state.preview.sheets) : null;
        var format = h("div", {class: "cdi-card"},
            h("h3", {class: "cdi-card__title", text: "How to read it"}),
            h("div", {class: "cdi-grid"},
                field("Format", select([{value: "xlsx", label: "Excel (xlsx, xls, ods)"}, {value: "csv", label: "CSV / text"}, {value: "json", label: "JSON"}], s.format, function (v) { s.format = v; markDirty(); renderTab(); loadPreview(true); }, {disabled: !manage})),
                s.format === "xlsx" ? field("Sheet", sheetOptions ? select(sheetOptions, s.sheet, changeAndPreview("sheet"), {disabled: !manage}) : input(s.sheet, changeAndPreview("sheet"), {placeholder: "First sheet", disabled: !manage}), "Name of the sheet with the data.") : null,
                s.format !== "json" ? field("Header row", input(s.headerRow, changeAndPreview("headerRow", true), {type: "number", min: 0, disabled: !manage}), "Row with the column names (0: none, columns are named Column 1, 2, …).") : null,
                s.format === "csv" ? field("Delimiter", select([{value: "auto", label: "Detect"}, {value: ",", label: "Comma ,"}, {value: ";", label: "Semicolon ;"}, {value: "\\t", label: "Tab"}, {value: "|", label: "Pipe |"}], s.delimiter, changeAndPreview("delimiter"), {disabled: !manage})) : null,
                s.format === "csv" ? field("Encoding", select(["UTF-8", "Windows-1252", "ISO-8859-1", "ISO-8859-15", "UTF-16"], s.encoding, changeAndPreview("encoding"), {disabled: !manage})) : null,
                s.format === "json" ? field("Path to the list", input(s.jsonPath, changeAndPreview("jsonPath"), {placeholder: "e.g. data.products", disabled: !manage}), "Leave empty when the file is the list.") : null
            )
        );
        return [where, format, previewCard()];
    }

    function uploadBox(s) {
        var file = h("input", {type: "file", accept: ".xlsx,.xls,.xlsm,.ods,.csv,.txt,.tsv,.json", class: "cdi-sr", onchange: function () {
            if (file.files[0]) {
                upload(file.files[0]);
            }
        }});
        var status;
        if (state.uploading) {
            status = h("div", {class: "cdi-file cdi-file--busy"}, h("span", {class: "cdi-spinner"}), "Uploading " + state.uploading + "… The file is kept as soon as this finishes, saving is not needed for it.");
        } else if (s.hasUpload) {
            status = h("div", {class: "cdi-file"}, "✓ File uploaded: ", h("b", {text: s.uploadedName}), s.uploadedAt ? h("span", {text: "(" + date(s.uploadedAt) + ")"}) : null);
        } else {
            status = h("div", {class: "cdi-file cdi-file--none", text: "No file uploaded yet."});
        }
        var drop = h("div", {class: "cdi-drop", tabindex: "0", role: "button", onclick: function () { file.click(); },
            onkeydown: function (e) { if (e.key === "Enter" || e.key === " ") { e.preventDefault(); file.click(); } },
            ondragover: function (e) { e.preventDefault(); drop.classList.add("cdi-drop--over"); },
            ondragleave: function () { drop.classList.remove("cdi-drop--over"); },
            ondrop: function (e) { e.preventDefault(); drop.classList.remove("cdi-drop--over"); if (e.dataTransfer.files[0]) { upload(e.dataTransfer.files[0]); } }
        }, s.hasUpload ? "Drop another file here, or click to choose one" : "Drop the file here, or click to choose it (xlsx, csv, json)");
        return [status, state.current.template.canRun ? drop : null, file];
    }

    function previewCard() {
        var p = state.preview;
        var body;
        if (!p) {
            body = h("p", {class: "cdi-muted", text: "Upload a file (or set the path or URL) to see its first rows."});
        } else if (p.error) {
            body = h("div", {class: "cdi-callout cdi-callout--error", text: p.error});
        } else {
            body = h("div", {class: "cdi-table-wrap"}, h("table", {class: "cdi-table"},
                h("thead", {}, h("tr", {}, h("th", {text: "Row"}), p.headers.map(function (x) { return h("th", {text: x}); }))),
                h("tbody", {}, p.rows.map(function (r) {
                    return h("tr", {}, h("td", {class: "cdi-num", text: r.row}), p.headers.map(function (x, i) { return h("td", {class: "cdi-cell-clip", title: r.values[i] === null ? "" : String(r.values[i]), text: r.values[i] === null ? "" : String(r.values[i])}); }));
                }))
            ));
        }
        return h("div", {class: "cdi-card"},
            h("h3", {class: "cdi-card__title"}, "First rows of the file", h("span", {class: "cdi-spacer"}), h("button", {class: "cdi-btn cdi-btn--small", type: "button", onclick: function () { loadPreview(false); }, text: "Reload"})),
            body
        );
    }

    // ---- Mappings

    function describeType(kind, type) {
        var list = state.meta[kind] || [];
        for (var i = 0; i < list.length; i++) {
            if (list[i].type === type) {
                return list[i];
            }
        }
        return {type: type, label: type + " (not installed)", settings: []};
    }

    function defaults(schema) {
        var settings = {};
        schema.settings.forEach(function (s) {
            if (s.default !== null && s.default !== undefined && s.default !== "") {
                settings[s.name] = s.default;
            }
        });
        return settings;
    }

    function tabMappings() {
        var d = state.draft;
        var manage = cfg.canManage;
        var info = classInfo(d.className);
        var toolbar = h("div", {class: "cdi-row", style: "margin-bottom:12px"},
            manage ? h("button", {class: "cdi-btn", type: "button", text: "Add mapping", onclick: function () {
                d.config.mappings.push({label: "", columns: [], operators: [{type: "trim", settings: {mode: "both"}}], target: {type: "direct", settings: {field: "", emptyCell: "keep"}}, required: false, hint: ""});
                markDirty();
                renderTab();
            }}) : null,
            manage ? h("button", {class: "cdi-btn", type: "button", text: "Map remaining columns", title: "Adds a mapping for every column of the file that has none, to the field with the same name", onclick: function () { mapRemaining(info); }}) : null,
            h("span", {class: "cdi-spacer"}),
            h("button", {id: "cdi-dry", class: "cdi-btn cdi-btn--primary", type: "button", text: "Preview first 20 rows", onclick: dryRun})
        );
        var list = d.config.mappings.map(function (m, i) { return mappingCard(m, i, info); });
        if (!list.length) {
            list = h("div", {class: "cdi-card cdi-muted", text: "No mappings yet. Add one per column you want to import, or let \"Map remaining columns\" start them for you."});
        }
        return [toolbar, dryRunCard(), list];
    }

    function mapRemaining(info) {
        var d = state.draft;
        var used = {};
        d.config.mappings.forEach(function (m) { m.columns.forEach(function (c) { used[String(c).toLowerCase()] = true; }); });
        var matchColumn = (d.config.resolver.match.settings || {}).column;
        var fields = info ? info.fields : [];
        var added = 0;
        headers().forEach(function (header) {
            var key = header.replace(/\*$/, "").trim().toLowerCase();
            if (!key || used[header.toLowerCase()]) {
                return;
            }
            var f = null;
            fields.forEach(function (x) {
                if (!f && (x.name.toLowerCase() === key || String(x.title).toLowerCase() === key)) {
                    f = x;
                }
            });
            var mapping = {label: header.replace(/\*$/, "").trim(), columns: [header], operators: [{type: "trim", settings: {mode: "both"}}], target: {type: "direct", settings: {field: f ? f.name : "", emptyCell: "keep"}}, required: false, hint: ""};
            if (f && (f.type === "numeric" || f.type === "slider")) {
                mapping.operators = [{type: "numeric", settings: {min: 0}}];
            } else if (f && (f.type === "checkbox" || f.type === "booleanSelect")) {
                mapping.operators = [{type: "boolean", settings: {}}];
            } else if (f && (f.type === "date" || f.type === "datetime")) {
                mapping.operators = [{type: "date", settings: {formats: "Y-m-d, d.m.Y"}}];
            }
            if (matchColumn && String(matchColumn).toLowerCase() === header.toLowerCase()) {
                mapping.required = "always";
            }
            d.config.mappings.push(mapping);
            added++;
        });
        if (!added) {
            toast(headers().length ? "Every column already has a mapping." : "Upload a file first, its columns are used.");
            return;
        }
        markDirty();
        toast(added + " mapping(s) added. Check the targets marked in orange.");
        renderTab();
    }

    function mappingCard(m, index, info) {
        var d = state.draft;
        var manage = cfg.canManage;
        var collapsed = state.collapsed[index];
        var all = headers();
        var targetSchema = describeType("targets", m.target.type);

        var columns = h("div", {class: "cdi-mapping__col"},
            h("h4", {text: "Column(s)"}),
            h("div", {class: "cdi-chips"}, m.columns.map(function (c, ci) {
                return h("span", {class: "cdi-chip"}, typeof c === "number" ? "Column " + (c + 1) : c, manage ? h("button", {type: "button", "aria-label": "Remove column " + c, text: "×", onclick: function () {
                    m.columns.splice(ci, 1);
                    markDirty();
                    renderTab();
                }}) : null);
            })),
            manage ? combo("", all, function () {}, m.columns.length ? "Add another column" : "Choose a column") : null,
            h("label", {class: "cdi-field", style: "margin-top:8px"},
                h("span", {class: "cdi-field__label", text: "Required"}),
                select([{value: "", label: "No"}, {value: "new", label: "For new objects"}, {value: "always", label: "Always"}], m.required || "", function (v) { m.required = v || false; markDirty(); }, {disabled: !manage})
            )
        );
        if (manage) {
            var comboInput = columns.querySelector("input");
            var addColumn = function () {
                var v = comboInput.value.trim();
                if (!v) {
                    return;
                }
                var value = /^#\d+$/.test(v) ? Number(v.slice(1)) - 1 : v;
                if (m.columns.indexOf(value) < 0) {
                    m.columns.push(value);
                    if (!m.label) {
                        m.label = String(v).replace(/\*$/, "").trim();
                    }
                    markDirty();
                }
                renderTab();
            };
            comboInput.addEventListener("change", addColumn);
            comboInput.addEventListener("keydown", function (e) { if (e.key === "Enter") { e.preventDefault(); addColumn(); } });
        }

        var operators = h("div", {class: "cdi-mapping__col"}, h("h4", {text: "Operators (in this order)"}));
        m.operators.forEach(function (op, oi) {
            var schema = describeType("operators", op.type);
            operators.appendChild(h("div", {class: "cdi-op"},
                h("div", {class: "cdi-op__head"},
                    select(state.meta.operators.map(function (o) { return {value: o.type, label: o.label}; }).concat(schema.label.indexOf("not installed") > 0 ? [{value: op.type, label: schema.label}] : []), op.type, function (v) {
                        m.operators[oi] = {type: v, settings: defaults(describeType("operators", v))};
                        markDirty();
                        renderTab();
                    }, {disabled: !manage, "aria-label": "Operator"}),
                    manage ? h("button", {class: "cdi-btn cdi-btn--small cdi-btn--ghost", type: "button", title: "Move up", text: "↑", disabled: oi === 0, onclick: function () { move(m.operators, oi, -1); }}) : null,
                    manage ? h("button", {class: "cdi-btn cdi-btn--small cdi-btn--ghost", type: "button", title: "Remove", text: "×", onclick: function () { m.operators.splice(oi, 1); markDirty(); renderTab(); }}) : null
                ),
                settingsForm(schema.settings, op.settings, {info: info, isTarget: false})
            ));
        });
        if (manage) {
            operators.appendChild(h("button", {class: "cdi-btn cdi-btn--small", type: "button", text: "+ Operator", onclick: function () {
                m.operators.push({type: "trim", settings: {mode: "both"}});
                markDirty();
                renderTab();
            }}));
        }
        if (!m.operators.length) {
            operators.appendChild(h("p", {class: "cdi-summary", text: "The cell goes to the target as it is."}));
        }

        var target = h("div", {class: "cdi-mapping__col"},
            h("h4", {text: "Target"}),
            select(state.meta.targets.map(function (t) { return {value: t.type, label: t.label}; }), m.target.type, function (v) {
                m.target = {type: v, settings: defaults(describeType("targets", v))};
                markDirty();
                renderTab();
            }, {disabled: !manage, "aria-label": "Target", style: "margin-bottom:8px"}),
            settingsForm(targetSchema.settings, m.target.settings, {info: info, isTarget: true, targetType: m.target.type}),
            h("label", {class: "cdi-field", style: "margin-top:8px"}, h("span", {class: "cdi-field__label", text: "Note in the Excel sheet"}), input(m.hint, function (v) { m.hint = v; markDirty(); }, {disabled: !manage, placeholder: "Optional"}))
        );

        var summary = (m.columns.length ? m.columns.map(function (c) { return typeof c === "number" ? "Column " + (c + 1) : c; }).join(" + ") : "fixed value") + " → " +
            (m.operators.length ? m.operators.map(function (o) { return describeType("operators", o.type).label; }).join(" → ") + " → " : "") +
            targetSchema.label + (m.target.settings.field ? ": " + m.target.settings.field : "") + (m.target.settings.key ? " / " + m.target.settings.key : "");
        var missingField = !m.target.settings.field;

        return h("div", {class: "cdi-mapping" + (collapsed ? " cdi-mapping--collapsed" : "")},
            h("div", {class: "cdi-mapping__head"},
                h("button", {class: "cdi-btn cdi-btn--small cdi-btn--ghost", type: "button", "aria-expanded": collapsed ? "false" : "true", title: collapsed ? "Show" : "Hide", text: collapsed ? "▸" : "▾", onclick: function () { state.collapsed[index] = !collapsed; renderTab(); }}),
                manage ? input(m.label, function (v) { m.label = v; markDirty(); }, {placeholder: "Label (used in messages)", "aria-label": "Label"}) : h("b", {text: m.label}),
                h("span", {class: "cdi-summary", style: missingField ? "color:var(--cdi-warning)" : null, text: missingField ? "Choose the target field" : summary}),
                h("span", {class: "cdi-spacer"}),
                manage ? h("button", {class: "cdi-btn cdi-btn--small cdi-btn--ghost", type: "button", title: "Move up", text: "↑", disabled: index === 0, onclick: function () { move(d.config.mappings, index, -1); }}) : null,
                manage ? h("button", {class: "cdi-btn cdi-btn--small cdi-btn--ghost", type: "button", title: "Move down", text: "↓", disabled: index === d.config.mappings.length - 1, onclick: function () { move(d.config.mappings, index, 1); }}) : null,
                manage ? h("button", {class: "cdi-btn cdi-btn--small cdi-btn--ghost", type: "button", title: "Duplicate", text: "⧉", onclick: function () { d.config.mappings.splice(index + 1, 0, clone(m)); markDirty(); renderTab(); }}) : null,
                manage ? h("button", {class: "cdi-btn cdi-btn--small cdi-btn--danger", type: "button", text: "Remove", onclick: function () { d.config.mappings.splice(index, 1); state.collapsed = {}; markDirty(); renderTab(); }}) : null
            ),
            h("div", {class: "cdi-mapping__body"}, columns, operators, target)
        );
    }

    function move(list, index, delta) {
        var item = list.splice(index, 1)[0];
        list.splice(index + delta, 0, item);
        state.collapsed = {};
        markDirty();
        renderTab();
    }

    /**
     * A form for the settings of an operator, target or match strategy, from the schema the server describes.
     * ctx: {info: class info of the template class, isTarget, targetType}
     */
    function settingsForm(schema, settings, ctx) {
        var manage = cfg.canManage;
        var box = h("div", {class: "cdi-settings"});
        schema.forEach(function (s) {
            var value = settings[s.name];
            var set = function (v) {
                if (v === "" || v === null) {
                    delete settings[s.name];
                } else {
                    settings[s.name] = v;
                }
                markDirty();
            };
            var setAndRender = function (v) { set(v); renderTab(); };
            var control;
            switch (s.type) {
                case "checkbox":
                    box.appendChild(checkbox(s.label, value === undefined ? !!s.default : !!value, function (v) { settings[s.name] = v; markDirty(); }));
                    return;
                case "select":
                    control = select(s.options, value === undefined ? s.default : value, setAndRender, {disabled: !manage});
                    break;
                case "number":
                    control = input(value === undefined ? (s.default === null ? "" : s.default) : value, function (v) { settings[s.name] = v === "" ? "" : Number(v); markDirty(); }, {type: "number", step: "any", disabled: !manage});
                    break;
                case "textarea":
                    control = h("textarea", {class: "cdi-textarea", disabled: !manage, oninput: function (e) { set(e.target.value); }}, value || "");
                    break;
                case "class":
                    control = select([{value: "", label: "—"}].concat(state.meta.classes.map(function (c) { return {value: c.name, label: c.name}; })), value || "", setAndRender, {disabled: !manage});
                    break;
                case "language":
                    control = select([{value: "", label: "Default"}].concat(state.meta.languages), value || "", set, {disabled: !manage});
                    break;
                case "unit":
                    control = combo(value || "", state.meta.units.map(function (u) { return {value: u.abbreviation, label: u.name}; }), set, "e.g. kg");
                    break;
                case "column":
                    control = combo(value === undefined ? "" : value, headers(), set, "Column of the file");
                    break;
                case "field":
                    control = combo(value || "", function () { return fieldOptions(s, settings, ctx); }, set, "Field name");
                    break;
                case "csGroup":
                    control = combo(value || "", function () { return csGroups(settings, ctx).map(function (g) { return g.name; }); }, set, "Group name");
                    break;
                case "csKey":
                    control = combo(value || "", function () { return csKeys(settings, ctx).map(function (k) { return {value: k.name, label: k.title + " (" + k.type + ")"}; }); }, set, "Key name");
                    break;
                default:
                    control = input(value === undefined ? (s.default === null ? "" : s.default) : value, set, {disabled: !manage});
            }
            if (!manage && control.querySelector) {
                var inner = control.querySelector("input");
                if (inner) {
                    inner.disabled = true;
                }
            }
            box.appendChild(field(s.label + (s.required ? " *" : ""), control, s.help));
        });
        return box;
    }

    function fieldOptions(s, settings, ctx) {
        var info = ctx.info;
        // "field" of a target is a field of the template's class; other field settings belong to the class chosen next to them
        if (!(ctx.isTarget && s.name === "field") && settings["class"]) {
            info = classInfo(settings["class"]);
        }
        if (!info) {
            return [];
        }
        var fields = info.fields;
        if (ctx.isTarget && s.name === "field" && ctx.targetType === "classificationStore") {
            fields = fields.filter(function (f) { return f.type === "classificationstore"; });
        }
        return fields.map(function (f) {
            return {value: f.name, label: f.title + " · " + f.type + (f.localized ? " · localized" : "") + (f.mandatory ? " · mandatory" : "")};
        });
    }

    function csGroups(settings, ctx) {
        var info = ctx.info;
        if (!info || !info.stores) {
            return [];
        }
        var name = settings.field || Object.keys(info.stores)[0];
        return info.stores[name] || [];
    }

    function csKeys(settings, ctx) {
        var groups = csGroups(settings, ctx);
        var keys = [];
        groups.forEach(function (g) {
            if (!settings.group || g.name === settings.group || String(g.id) === String(settings.group)) {
                keys = keys.concat(g.keys);
            }
        });
        return keys;
    }

    function dryRunCard() {
        var r = state.dryRun;
        if (!r) {
            return null;
        }
        if (r.problems && r.problems.length) {
            return h("div", {class: "cdi-callout cdi-callout--warning"}, h("b", {text: "Fix the template first:"}), h("ul", {}, r.problems.map(function (p) { return h("li", {text: p}); })));
        }
        var counts = {created: 0, updated: 0, unchanged: 0, skipped: 0, refused: 0};
        r.rows.forEach(function (row) { counts[row.action] = (counts[row.action] || 0) + 1; });
        return h("div", {class: "cdi-card"},
            h("h3", {class: "cdi-card__title"}, "Preview of the first " + r.rows.length + " rows (nothing was saved)", h("span", {class: "cdi-spacer"}),
                h("button", {class: "cdi-btn cdi-btn--small", type: "button", text: "Close", onclick: function () { state.dryRun = null; renderTab(); }})),
            h("div", {class: "cdi-counts", style: "margin-bottom:10px"},
                ["created", "updated", "unchanged", "skipped", "refused"].map(function (k) {
                    return h("div", {class: "cdi-count"}, h("b", {text: counts[k] || 0}), h("span", {text: {created: "would be created", updated: "would be updated", unchanged: "unchanged", skipped: "skipped", refused: "refused"}[k]}));
                })),
            h("div", {class: "cdi-table-wrap"}, h("table", {class: "cdi-table"},
                h("thead", {}, h("tr", {}, ["Row", "Identifier", "Result", "Values / reason"].map(function (x) { return h("th", {text: x}); }))),
                h("tbody", {}, r.rows.map(function (row) {
                    var detail = row.action === "refused" || row.action === "skipped"
                        ? h("span", {style: "color:var(--cdi-error)", text: row.problems && row.problems.length ? row.problems.join("; ") : row.message})
                        : h("ul", {class: "cdi-changes"}, Object.keys(row.changes || {}).map(function (k) { return h("li", {title: row.changes[k]}, h("b", {text: k + ": "}), row.changes[k]); }));
                    return h("tr", {}, h("td", {class: "cdi-num", text: row.row}), h("td", {text: row.identifier}), h("td", {}, badge(row.action), row.path ? h("div", {class: "cdi-summary", text: row.path}) : null), h("td", {}, detail));
                }))
            ))
        );
    }

    // ---- Resolver

    function tabResolver() {
        var r = state.draft.config.resolver;
        var manage = cfg.canManage;
        var info = classInfo(state.draft.className);
        var strategy = describeType("strategies", r.match.type);
        return [
            h("div", {class: "cdi-card"},
                h("h3", {class: "cdi-card__title", text: "Finding existing objects"}),
                h("p", {class: "cdi-card__sub", text: "Each row is matched to an object. A row that finds one updates it, the others create new objects."}),
                h("div", {class: "cdi-grid"},
                    field("Match", select(state.meta.strategies.map(function (s) { return {value: s.type, label: s.label}; }), r.match.type, function (v) {
                        r.match = {type: v, settings: Object.assign(defaults(describeType("strategies", v)), {column: r.match.settings.column, label: r.match.settings.label})};
                        markDirty();
                        renderTab();
                    }, {disabled: !manage})),
                    settingsForm(strategy.settings, r.match.settings, {info: info, isTarget: true})
                )
            ),
            h("div", {class: "cdi-card"},
                h("h3", {class: "cdi-card__title", text: "What the import may do"}),
                h("div", {class: "cdi-row"},
                    manage ? checkbox("Create new objects", r.create, function (v) { r.create = v; markDirty(); }) : null,
                    manage ? checkbox("Update existing objects", r.update, function (v) { r.update = v; markDirty(); }) : null
                ),
                h("div", {class: "cdi-grid", style: "margin-top:12px"},
                    field("Published", select([{value: "always", label: "Always publish saved objects"}, {value: "keep", label: "Publish new ones, keep the state of existing ones"}, {value: "never", label: "New ones unpublished, keep the state of existing ones"}], r.publish, function (v) { r.publish = v; markDirty(); }, {disabled: !manage}))
                )
            ),
            h("div", {class: "cdi-card"},
                h("h3", {class: "cdi-card__title", text: "Where new objects go"}),
                h("div", {class: "cdi-grid"},
                    field("Folder", select([{value: "static", label: "Always the same folder"}, {value: "column", label: "Below a folder, from a column"}], r.folder.type, function (v) { r.folder.type = v; markDirty(); renderTab(); }, {disabled: !manage})),
                    field(r.folder.type === "column" ? "Base folder" : "Folder", input(r.folder.path, function (v) { r.folder.path = v; markDirty(); }, {placeholder: "/Products/Supplier ACME", disabled: !manage}), "Created when missing."),
                    r.folder.type === "column" ? field("Folder column", combo(r.folder.column || "", headers(), function (v) { r.folder.column = v; markDirty(); }), "e.g. \"Walkers/Folding\": a sub-folder of the base folder.") : null,
                    field("Object key from column", combo(r.key.column || "", headers(), function (v) { r.key.column = v || null; markDirty(); }, "Default: the identifier"), "The name of new objects in the tree.")
                )
            )
        ];
    }

    // ---- Processing, schedule, permissions

    function tabProcessing() {
        var p = state.draft.config.processing;
        var manage = cfg.canManage;
        return h("div", {class: "cdi-card"},
            h("h3", {class: "cdi-card__title", text: "Processing"}),
            h("div", {class: "cdi-grid"},
                field("Rows per batch", input(p.batchSize, function (v) { p.batchSize = Number(v) || 200; markDirty(); }, {type: "number", min: 1, max: 5000, disabled: !manage}), "Each batch is one Messenger message."),
                field("Batches", select([{value: "sequential", label: "One after another (file order)"}, {value: "parallel", label: "In parallel, on all workers"}], p.mode, function (v) { p.mode = v; markDirty(); }, {disabled: !manage}), "Parallel is faster with several workers. Keep sequential when rows depend on each other (e.g. variants after their parent).")
            ),
            h("div", {class: "cdi-row", style: "margin-top:12px"},
                manage ? checkbox("Skip rows that did not change since the last import", p.skipUnchanged, function (v) { p.skipUnchanged = v; markDirty(); }) : null
            ),
            h("p", {class: "cdi-field__help", style: "margin-top:8px", text: "Imports run in the background: bin/console messenger:consume catlyn_data_import must be running (as a service or in supervisord)."})
        );
    }

    function tabSchedule() {
        var s = state.draft.config.schedule;
        var manage = cfg.canManage;
        var source = state.draft.config.source;
        return h("div", {class: "cdi-card"},
            h("h3", {class: "cdi-card__title", text: "Schedule"}),
            source.type === "upload" ? h("div", {class: "cdi-callout cdi-callout--info", text: "Scheduled imports read a file on the server or a URL. Change the source first (Source tab)."}) : null,
            h("div", {class: "cdi-grid"},
                field("When (cron)", input(s.cron, function (v) { s.cron = v; markDirty(); }, {placeholder: "e.g. 0 6 * * 1-5", disabled: !manage}), "minute hour day month weekday. Empty: no schedule.")
            ),
            h("ul", {class: "cdi-field__help", style: "margin-top:10px"},
                h("li", {}, h("code", {text: "0 6 * * *"}), " every day at 6:00"),
                h("li", {}, h("code", {text: "30 5 * * 1-5"}), " workdays at 5:30"),
                h("li", {}, h("code", {text: "0 */4 * * *"}), " every 4 hours"),
                h("li", {}, h("code", {text: "@weekly"}), " Sundays at midnight")
            ),
            h("p", {class: "cdi-field__help", style: "margin-top:8px", text: "Scheduled runs start from Catlyn's maintenance job (bin/console catlyn:maintenance, every 5 minutes)."})
        );
    }

    function tabPermissions() {
        var p = state.draft.config.permissions;
        var manage = cfg.canManage;
        var toggle = function (list, name) {
            return function (on) {
                var i = list.indexOf(name);
                if (on && i < 0) {
                    list.push(name);
                } else if (!on && i >= 0) {
                    list.splice(i, 1);
                }
                markDirty();
            };
        };
        var group = function (title, names, list) {
            return h("div", {class: "cdi-card"},
                h("h3", {class: "cdi-card__title", text: title}),
                names.length ? h("div", {class: "cdi-grid"}, names.map(function (n) {
                    return manage ? checkbox(n, list.indexOf(n) >= 0, toggle(list, n)) : h("span", {text: (list.indexOf(n) >= 0 ? "✓ " : "") + n});
                })) : h("p", {class: "cdi-muted", text: "None."}));
        };
        return [
            h("div", {class: "cdi-callout cdi-callout--info", text: "Users with \"Data Import: manage templates\" may run every template. Users with \"Data Import: run imports\" may run this template; tick users or roles below to allow only them. Nothing ticked: all of them."}),
            group("Roles", state.meta.roles, p.roles),
            group("Users", state.meta.users, p.users)
        ];
    }

    // ---- Runs

    function runDialog() {
        var options = {dryRun: false, limit: ""};
        var dialog = h("dialog", {class: "cdi-dialog"});
        var source = state.draft.config.source;
        var what = source.type === "upload" ? (source.hasUpload ? "the uploaded file " + source.uploadedName : null) : (source.type === "path" ? source.path : source.url);
        append(dialog, h("form", {method: "dialog", onsubmit: function (e) {
                e.preventDefault();
                dialog.close();
                dialog.remove();
                startRun({dryRun: options.dryRun, limit: options.limit ? Number(options.limit) : null});
            }},
            h("div", {class: "cdi-dialog__body"},
                h("h2", {text: "Start import"}),
                what ? h("p", {}, "Imports ", h("b", {text: what}), " with \"" + state.draft.name + "\".") : h("div", {class: "cdi-callout cdi-callout--warning", text: "Upload a file first (Source tab)."}),
                state.dirty ? h("p", {class: "cdi-dirty", text: "Your changes are saved first."}) : null,
                checkbox("Dry run: check every row, save nothing", false, function (v) { options.dryRun = v; }),
                field("Only the first rows", input("", function (v) { options.limit = v; }, {type: "number", min: 1, placeholder: "All rows"}))
            ),
            h("div", {class: "cdi-dialog__foot"},
                h("button", {class: "cdi-btn", type: "button", onclick: function () { dialog.close(); dialog.remove(); }, text: "Cancel"}),
                h("button", {class: "cdi-btn cdi-btn--primary", type: "submit", disabled: !what, text: "Start"})
            )
        ));
        document.body.appendChild(dialog);
        dialog.showModal();
    }

    function tabRuns() {
        var runs = state.current.runs;
        if (!runs.length) {
            return h("div", {class: "cdi-card cdi-muted", text: "This template has not been run yet. Start import… runs it; a dry run shows what would happen without saving."});
        }
        var table = h("div", {class: "cdi-table-wrap", style: "max-height:300px"}, h("table", {class: "cdi-table"},
            h("thead", {}, h("tr", {}, ["Run", "Started", "By", "File", "Status", "Progress", "New", "Updated", "Unchanged", "Refused"].map(function (x) { return h("th", {text: x}); }))),
            h("tbody", {}, runs.map(function (r) {
                return h("tr", {"aria-selected": state.run && state.run.run.id === r.id ? "true" : "false", style: "cursor:pointer", onclick: function () { showRun(r.id); }},
                    h("td", {text: "#" + r.id + (r.dryRun ? " (dry)" : "")}),
                    h("td", {text: date(r.startedAt)}),
                    h("td", {text: r.trigger}),
                    h("td", {class: "cdi-cell-clip", title: r.fileName, text: r.fileName}),
                    h("td", {}, badge(r.status)),
                    h("td", {}, h("div", {class: "cdi-progress", title: Math.round(r.progress) + "%"}, h("div", {class: "cdi-progress__bar", style: "width:" + r.progress + "%"}))),
                    h("td", {class: "cdi-num", text: r.created}), h("td", {class: "cdi-num", text: r.updated}), h("td", {class: "cdi-num", text: r.unchanged}), h("td", {class: "cdi-num", text: r.refused})
                );
            }))
        ));
        return [table, runDetail()];
    }

    function runDetail() {
        if (!state.run) {
            return null;
        }
        var r = state.run.run;
        var active = r.status === "preparing" || r.status === "running";
        var filters = [["refused", "Refused"], ["skipped", "Skipped"], ["warning", "Warnings"], ["created", "Created"], ["updated", "Updated"], ["all", "All"]];
        var rows = state.run.rows;
        return h("div", {class: "cdi-card", style: "margin-top:12px"},
            h("h3", {class: "cdi-card__title"}, "Run #" + r.id + (r.dryRun ? " (dry run, nothing saved)" : ""), badge(r.status), h("span", {class: "cdi-spacer"}),
                active ? h("button", {class: "cdi-btn cdi-btn--small cdi-btn--danger", type: "button", text: "Cancel", onclick: function () {
                    api("POST", "/runs/" + r.id + "/cancel", {}).then(function () { showRun(r.id); refreshRuns(); }).catch(fail);
                }}) : null,
                !active && state.run.hasFile && state.current.template.canRun ? h("button", {class: "cdi-btn cdi-btn--small", type: "button", text: "Run again with the same file", onclick: function () {
                    api("POST", "/runs/" + r.id + "/rerun", {}).then(function (data) { toast("Started again."); showRun(data.run.id); refreshRuns(); }).catch(fail);
                }}) : null,
                state.run.hasFile ? h("a", {class: "cdi-btn cdi-btn--small", href: cfg.api + "/runs/" + r.id + "/file", text: "File"}) : null,
                r.refused ? h("a", {class: "cdi-btn cdi-btn--small", href: cfg.api + "/runs/" + r.id + "/refused.csv", text: "Refused rows (CSV)"}) : null
            ),
            h("div", {class: "cdi-row", style: "margin-bottom:10px"},
                h("div", {class: "cdi-progress", style: "flex:1"}, h("div", {class: "cdi-progress__bar", style: "width:" + r.progress + "%"})),
                h("span", {class: "cdi-muted", text: r.processed + " of " + r.total + " rows" + (r.finishedAt ? " · finished " + date(r.finishedAt) : "")})
            ),
            h("div", {class: "cdi-counts", style: "margin-bottom:10px"},
                [["created", r.dryRun ? "would be created" : "created"], ["updated", r.dryRun ? "would be updated" : "updated"], ["unchanged", "unchanged / skipped"], ["refused", "refused"]].map(function (c) {
                    return h("div", {class: "cdi-count"}, h("b", {text: r[c[0]]}), h("span", {text: c[1]}));
                })),
            r.message ? h("div", {class: "cdi-callout " + (r.status === "failed" ? "cdi-callout--error" : "cdi-callout--info"), text: r.message}) : null,
            h("div", {class: "cdi-row", style: "margin-bottom:8px"}, filters.map(function (f) {
                return h("button", {class: "cdi-btn cdi-btn--small" + (state.runFilter === f[0] ? " cdi-btn--primary" : ""), type: "button", text: f[1], onclick: function () { state.runFilter = f[0]; showRun(r.id); }});
            })),
            rows.length ? h("div", {class: "cdi-table-wrap"}, h("table", {class: "cdi-table"},
                h("thead", {}, h("tr", {}, ["Row", "Identifier", "Result", "Message", "Object"].map(function (x) { return h("th", {text: x}); }))),
                h("tbody", {}, rows.map(function (row) {
                    var message = row.message || "";
                    if (row.outcome === "created" || row.outcome === "updated") {
                        try {
                            var changes = JSON.parse(message);
                            message = Object.keys(changes).map(function (k) { return k + ": " + changes[k]; }).join(" · ");
                        } catch (e) { /* plain text */ }
                    }
                    return h("tr", {},
                        h("td", {class: "cdi-num", text: row.row_number || ""}),
                        h("td", {text: row.identifier}),
                        h("td", {}, badge(row.outcome)),
                        h("td", {style: row.outcome === "refused" ? "color:var(--cdi-error)" : null, text: message}),
                        h("td", {}, row.object_id ? objectLink(row.object_id) : null)
                    );
                }))
            )) : h("p", {class: "cdi-muted", text: active ? "Working…" : "No rows in this list."})
        );
    }

    function objectLink(id) {
        var parent = window.parent && window.parent !== window ? window.parent : null;
        if (parent && parent.catlyn && parent.catlyn.helpers && parent.catlyn.helpers.openObject) {
            return h("a", {href: "#", text: id, onclick: function (e) { e.preventDefault(); parent.catlyn.helpers.openObject(id, "object"); }});
        }
        return h("span", {text: id});
    }

    // ----------------------------------------------------------------------------------------------- start

    document.getElementById("cdi-search").addEventListener("input", function (e) {
        state.search = e.target.value;
        renderList();
    });
    window.addEventListener("beforeunload", function (e) {
        if (state.dirty) {
            e.preventDefault();
            e.returnValue = "";
        }
    });
    document.addEventListener("keydown", function (e) {
        if ((e.metaKey || e.ctrlKey) && e.key === "s" && state.draft && cfg.canManage) {
            e.preventDefault();
            save();
        }
    });

    Promise.all([api("GET", "/meta"), loadList()]).then(function (results) {
        state.meta = results[0];
        cfg.canManage = state.meta.canManage;
        renderSideActions();
        if (cfg.openTemplate) {
            openTemplate(cfg.openTemplate);
        } else {
            renderEditor();
        }
    }).catch(function (e) {
        document.getElementById("cdi-main").innerHTML = "";
        document.getElementById("cdi-main").appendChild(h("div", {class: "cdi-callout cdi-callout--error", text: e.message}));
    });
})();
