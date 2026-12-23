// Page des questions de l'agent (questions.php) : DATA, Ajax et Notification sont fournis par la page.
var L = DATA.labels, root = document.getElementById('projectreview-questions'), cards = [];

function el(tag, cls, text) {
    var node = document.createElement(tag);
    if (cls) { node.className = cls; }
    if (text !== undefined) { node.textContent = text; }
    return node;
}

function button(cls, text, click) {
    var node = el('button', 'btn ' + cls, text);
    node.type = 'button';
    node.addEventListener('click', click);
    return node;
}

function call(name, args) {
    return Ajax.call([{methodname: 'local_projectreview_' + name, args: args}])[0];
}

function card(q, index) {
    var box = el('section', 'pr-card'), head = el('div', 'pr-head'), body = el('div', 'pr-body'), sum = el('div', 'pr-sum');
    head.appendChild(el('span', 'pr-step', (index + 1) + ' / ' + DATA.questions.length));
    head.appendChild(el('span', 'pr-criterion', L.criterion + ' : ' + q.criterion));
    box.appendChild(head);
    box.appendChild(el('h4', 'pr-question', q.question));
    box.appendChild(sum);
    box.appendChild(body);

    if (q.context) { body.appendChild(el('p', 'pr-context', q.context)); }

    // Règles proposées : un clic remplit la règle, encore modifiable.
    var list = el('div', 'pr-options'), rule = el('textarea', 'form-control pr-rule');
    list.setAttribute('role', 'group');
    list.setAttribute('aria-label', L.proposals);
    q.options.forEach(function(text, i) {
        var option = button('pr-option', '', function() { fill(text); });
        option.appendChild(el('span', 'pr-number', String(i + 1)));
        option.appendChild(el('span', '', text));
        if (i === 0) { option.appendChild(el('span', 'badge bg-info badge-info pr-badge', L.recommended)); }
        option.dataset.text = text;
        list.appendChild(option);
    });
    body.appendChild(list);

    // Discussion.
    var talk = el('div', 'pr-thread'), line = el('div', 'pr-send'), input = el('textarea', 'form-control'), send;
    body.appendChild(el('div', 'pr-label', L.discuss));
    body.appendChild(talk);
    input.rows = 1;
    input.placeholder = L.talkplaceholder;
    input.setAttribute('aria-label', L.talkplaceholder);
    input.maxLength = 2000;
    send = button('btn-secondary', L.send, speak);
    line.appendChild(input);
    line.appendChild(send);
    body.appendChild(line);
    input.addEventListener('keydown', function(e) {
        if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) { e.preventDefault(); speak(); }
    });

    // Règle retenue.
    var id = 'pr-rule-' + q.id, label = el('label', 'pr-label', L.rule), actions = el('div', 'pr-actions'), ok, no;
    label.htmlFor = id;
    rule.id = id;
    rule.rows = 2;
    rule.maxLength = 500;
    rule.placeholder = L.rule_desc;
    rule.addEventListener('input', mark);
    body.appendChild(label);
    body.appendChild(rule);
    ok = button('btn-primary', L.validate, function() { save(rule.value.trim()); });
    no = button('btn-link', L.dismiss, function() { save(''); });
    actions.appendChild(ok);
    actions.appendChild(no);
    body.appendChild(actions);

    function mark() {
        // La règle entière reste lisible.
        rule.style.height = 'auto';
        rule.style.height = (rule.scrollHeight + 4) + 'px';
        ok.disabled = rule.value.trim() === '';
        list.querySelectorAll('.pr-option').forEach(function(o) {
            var on = o.dataset.text === rule.value.trim();
            o.classList.toggle('pr-on', on);
            o.setAttribute('aria-pressed', on ? 'true' : 'false');
        });
    }

    function fill(text) {
        rule.value = text;
        mark();
    }

    function say(entry) {
        var teacher = entry.who === 'teacher', bubble = el('div', 'pr-bubble ' + (teacher ? 'pr-teacher' : 'pr-agent'));
        bubble.appendChild(el('div', 'pr-who', teacher ? L.you : L.agent));
        bubble.appendChild(el('div', 'pr-text', entry.text));
        if (entry.rule) {
            var proposal = el('div', 'pr-proposal');
            proposal.appendChild(el('div', '', entry.rule));
            proposal.appendChild(button('btn-sm btn-outline-primary', L.usethis, function() { fill(entry.rule); rule.focus(); }));
            bubble.appendChild(proposal);
        }
        talk.appendChild(bubble);
        return bubble;
    }

    function speak() {
        var text = input.value.trim(), wait;
        if (text === '' || send.disabled) { return; }
        var mine = say({who: 'teacher', text: text});
        wait = say({who: 'agent', text: L.thinkingnow});
        wait.classList.add('pr-wait');
        input.value = '';
        send.disabled = true;
        call('talk', {questionid: q.id, text: text}).then(function(r) {
            wait.remove();
            say({who: 'agent', text: r.reply, rule: r.rule}).scrollIntoView({block: 'nearest', behavior: 'smooth'});
            send.disabled = false;
            input.focus();
        }).catch(function(e) {
            // Le message n'est pas enregistré : il revient dans le champ.
            wait.remove();
            mine.remove();
            input.value = text;
            send.disabled = false;
            Notification.exception(e);
        });
    }

    function save(text) {
        ok.disabled = no.disabled = true;
        call('answer', {questionid: q.id, rule: text}).then(function(r) {
            q.open = false;
            q.answer = text;
            q.by = '';
            no.disabled = false;
            show(false);
            var state = document.getElementById('projectreview-state'), next = cards.filter(function(c) { return c.q.open; })[0];
            if (r.left === 0 && state) {
                state.textContent = L.allanswered;
                state.className = 'alert alert-success';
                state.scrollIntoView({block: 'center', behavior: 'smooth'});
            } else if (next) {
                next.show(true);
                next.box.scrollIntoView({block: 'start', behavior: 'smooth'});
            }
        }).catch(function(e) {
            no.disabled = false;
            mark();
            Notification.exception(e);
        });
    }

    function show(on) {
        body.hidden = !on;
        sum.hidden = on;
        sum.textContent = '';
        box.classList.toggle('pr-done', !q.open);
        if (on) { mark(); }
        if (!on) {
            sum.appendChild(el('div', 'pr-kept', q.open ? '' : ((q.answer ? '✔ ' + q.answer : L.norule))));
            if (q.by) { sum.appendChild(el('div', 'small text-muted', q.by)); }
            sum.appendChild(button('btn-sm btn-outline-secondary', q.open ? L.discuss : L.modify, function() { show(true); }));
        }
    }

    q.thread.forEach(say);
    fill(q.answer);
    root.appendChild(box);
    return {q: q, box: box, show: show};
}

DATA.questions.forEach(function(q, i) { cards.push(card(q, i)); });
var first = cards.filter(function(c) { return c.q.open; })[0];
cards.forEach(function(c) { c.show(c === first); });
