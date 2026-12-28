var Exment;
(function (Exment) {
    var _a;
    /** The record a formula reads was not answered: the answer of the server, or null when it was not a record. */
    class NoAnswer {
        constructor(xhr) {
            this.xhr = xhr;
        }
    }
    /**
     * Execute culc event.
     *
     * $formulaBox : Getting calc result box.
     * $triggerBox : Called event field box.
     * $targetBox : Set calc result field.
     */
    class CalcEvent {
        /** The key of a column of a block of the form. */
        static columnKey(block, column) {
            return (hasValue(block) ? block : 'default') + '/' + column;
        }
        /**
         * Calculate, counted as something the fields wait for (WebApi.isWaiting) until it has ended.
         *
         * What is calculated from all the rows, or in all the rows, is calculated once for the changes made
         * together (rows pasted, added or copied), when all of them are in.
         */
        static setCalc(calc_formula, $trigger = null, columns = []) {
            if (!hasValue(calc_formula)) {
                return Promise.resolve();
            }
            const depth = _a.depth + 1;
            const ofRow = ['sum', 'summary', 'count'].indexOf(calc_formula.type) < 0 && hasValue($trigger) && hasValue($trigger.closest('.has-many-table-row,.has-many-form'));
            if (ofRow) {
                return _a.start(calc_formula, $trigger, columns, depth, true);
            }
            const totals = _a.totals;
            const key = _a.columnKey(calc_formula.target_block, calc_formula.target_column);
            if (!totals[key]) {
                totals[key] = Exment.WebApi.track(new Promise((resolve) => { setTimeout(resolve, 0); }).then(() => {
                    delete totals[key];
                    // another form is shown since (setCalcEvent)
                    if (totals !== _a.totals) {
                        return;
                    }
                    return _a.start(calc_formula, $trigger, columns, depth);
                }));
            }
            return totals[key];
        }
        /**
         * Start a calculation: count it, and keep in mind the fields it could not calculate.
         */
        static async start(calc_formula, $trigger, columns, depth, ofRow = false) {
            const key = _a.columnKey(calc_formula.target_block, calc_formula.target_column);
            // of this form: another one may be shown when the answer comes (setCalcEvent)
            const { calculating, failed } = _a;
            const no = ++_a.started;
            const $tos = _a.getTargetFields($trigger, Exment.CommonEvent.getBlockElement(calc_formula.target_block), calc_formula);
            const fields = $tos.toArray();
            fields.forEach(field => _a.latest.set(field, no));
            // two formulas of a row that lead to a third, and back: more of them each time
            if (ofRow) {
                if (!Exment.WebApi.isWaiting()) {
                    _a.resetLoopConnt();
                }
                fields.forEach(field => {
                    const count = (_a.counts.get(field) || 0) + 1;
                    _a.counts.set(field, count);
                    depth = Math.max(depth, count);
                });
            }
            calculating[key] = (calculating[key] || 0) + 1;
            try {
                await Exment.WebApi.track(_a.calculate(calc_formula, $tos, columns, depth, no));
                // not when a later one of the field was started: that one counts
                fields.filter(field => _a.latest.get(field) === no).forEach(field => failed.delete(field));
                if (_a.failedKeys().length === 0) {
                    _a.closeNoAnswer();
                }
            }
            catch (e) {
                fields.filter(field => _a.latest.get(field) === no).forEach(field => failed.set(field, key));
                if (!(e instanceof NoAnswer)) {
                    throw e;
                }
                // not of the form before
                if (failed === _a.failed) {
                    _a.tellNoAnswer(e);
                }
            }
            finally {
                calculating[key]--;
            }
        }
        /**
         * The record of another table a formula reads. The same record asked for by many rows at once is
         * read once.
         */
        static findModel(table_name, value) {
            const models = _a.models;
            const key = table_name + '/' + value;
            if (!models[key]) {
                models[key] = Promise.resolve(Exment.CommonEvent.findModel(table_name, value)).then((model) => {
                    // an error page with the status 200, for example: not a record
                    if (hasValue(model) && typeof model !== 'object') {
                        throw new NoAnswer(null);
                    }
                    return model;
                }, (xhr) => {
                    throw new NoAnswer(xhr);
                });
                const ended = () => { delete models[key]; };
                models[key].then(ended, ended);
            }
            return models[key];
        }
        /**
         * set calc
         * data : has "to" and "options". options has properties "val" and "type"
         *
         */
        static async calculate(calc_formula, $tos, columns, depth, no) {
            // a formula that leads to itself: each calculation sets a value that starts the next one
            if (depth > 100) {
                if (!_a.showLoopError) {
                    alert('calc loop count is over 100. Please check calc setting.');
                    _a.showLoopError = true;
                }
                throw 'calc loop count is over 100. Please check calc setting.';
            }
            // console.log("---------------------------");
            let $targetBoxs = Exment.CommonEvent.getBlockElement(calc_formula.target_block);
            let force_caculate = false;
            // loop for calc target.
            for (let j = 0; j < $tos.length; j++) {
                let $to = $tos.eq(j);
                if (columns[calc_formula.target_block]) {
                    for (let column of columns[calc_formula.target_block]) {
                        if (column == $to[0].id) {
                            force_caculate = true;
                        }
                    }
                }
                for (let i = 0; i < calc_formula.formulas.length; i++) {
                    let formula = calc_formula.formulas[i];
                    // for creating array contains object "value0" and "calc_type" and "value1".
                    let formula_string = formula.formula_string;
                    if (!hasValue(formula_string)) {
                        continue;
                    }
                    // console.log($to);
                    // get options 
                    let options = formula.params;
                    let $targetBox = _a.getBlockByField($to, $targetBoxs);
                    let precision = await _a.executeCalc(formula_string, options, $targetBox, force_caculate);
                    // a later calculation of this field was started meanwhile: its result counts
                    if (_a.latest.get($to[0]) !== no) {
                        continue;
                    }
                    const before = _a.depth;
                    _a.depth = depth;
                    try {
                        Exment.CommonEvent.setValue($to, precision);
                    }
                    finally {
                        _a.depth = before;
                    }
                }
            }
        }
        /**
         * Execute calc
         * @param formula_string formula string. Replace number etc.
         * @param params calc parameter
         * @param $targetBox triggered box
         */
        static async executeCalc(formula_string, params, $targetBox, force_caculate = false) {
            let notCalc = false;
            for (let j = 0; j < params.length; j++) {
                let val = 0;
                // calc option
                let param = params[j];
                // when dynamic value, get value
                if (param.type == 'dynamic') {
                    val = rmcomma($targetBox.find(Exment.CommonEvent.getClassKey(param.formula_column)).val());
                    if (!hasValue(val)) {
                        if (force_caculate == true) {
                            val = 0;
                        }
                        else {
                            notCalc = true;
                            break;
                        }
                    }
                }
                // when summary value, get value
                else if (param.type == 'summary' || param.type == 'sum') {
                    let sum_count = 0;
                    let box = Exment.GetBox.make();
                    box.getBox().find('.has-many-' + param.child_relation_name + '-form:visible, .has-many-table-' + param.child_relation_name + '-row:visible')
                        .find(Exment.CommonEvent.getClassKey(param.formula_column))
                        .each(function () {
                        if (hasValue($(this).val())) {
                            sum_count += pFloat($(this).val());
                        }
                    });
                    val = sum_count;
                }
                // when count value, get count
                else if (param.type == 'count') {
                    let box = Exment.GetBox.make();
                    val = box.getBox().find('.has-many-' + param.child_relation_name + '-form:visible, .has-many-table-' + param.child_relation_name + '-row:visible').length;
                    if (!hasValue(val)) {
                        val = 0;
                    }
                }
                // when select_table value, get value from table
                else if (param.type == 'select_table') {
                    // find select target table
                    let $select = $targetBox.find(Exment.CommonEvent.getClassKey(param.select_pivot_column));
                    let table_name = $select.data('target_table_name');
                    // get selected table model
                    let model = await _a.findModel(table_name, $select.val());
                    // get value
                    if (hasValue(model)) {
                        val = model['value'][param.formula_column];
                        if (!hasValue(val)) {
                            if (force_caculate == true) {
                                val = 0;
                            }
                            else {
                                notCalc = true;
                                break;
                            }
                        }
                    }
                    else {
                        if (force_caculate == true) {
                            val = 0;
                        }
                        else {
                            notCalc = true;
                            break;
                        }
                    }
                }
                // when parent value, get value from parent_id or parent form
                else if (param.type == 'parent') {
                    // find parent target table
                    let $select = $('.parent_id[data-parent_id]');
                    // if has $select, this default form, so call CommonEvent.findModel
                    if (hasValue($select)) {
                        let table_name = $select.data('target_table_name');
                        // get selected table model
                        let model = await _a.findModel(table_name, $select.val());
                        // get value
                        if (hasValue(model)) {
                            val = model['value'][param.formula_column];
                            if (!hasValue(val)) {
                                if (force_caculate == true) {
                                    val = 0;
                                }
                                else {
                                    notCalc = true;
                                    break;
                                }
                            }
                        }
                        else {
                            if (force_caculate == true) {
                                val = 0;
                            }
                            else {
                                notCalc = true;
                                break;
                            }
                        }
                    }
                    // if not parent id, almost 1:n form, so get parent form
                    else {
                        let $parentBox = Exment.CommonEvent.getBlockElement('');
                        val = rmcomma($parentBox.find(Exment.CommonEvent.getClassKey(param.formula_column)).val());
                        if (!hasValue(val)) {
                            if (force_caculate == true) {
                                val = 0;
                            }
                            else {
                                notCalc = true;
                                break;
                            }
                        }
                    }
                }
                // replace value
                formula_string = formula_string.replace(param.key, val);
            }
            if (notCalc) {
                return null;
            }
            let result = math.evaluate(formula_string);
            if (result === Infinity || result === -Infinity || result === NaN) {
                return null;
            }
            return result;
        }
        /**
         * Get form block erea by event element. (hasmany or default form)
         * @param $target event called target
         */
        static getBlockByField($target, $parent) {
            // if has has-many-table-row or has-many-form, get parent 
            let $closest = $target.closest('.has-many-table-row,.has-many-form');
            if (hasValue($closest)) {
                return $closest;
            }
            if (hasValue($parent)) {
                return $parent;
            }
            return Exment.CommonEvent.getDefaultBox();
        }
        /**
         * Get target field.
         * (1) calc_formula is summary or count, return parent.
         * (2) form is 1:n and trigger is n, return closest child.
         * (3) form is 1:n and trigger is 1, return children item.
         * (4) Otherwise, return 1.
         */
        static getTargetFields($trigger, $targetBox, calc_formula) {
            if (calc_formula.type == 'sum' || calc_formula.type == 'summary' || calc_formula.type == 'count') {
                return Exment.CommonEvent.getDefaultBox().find(Exment.CommonEvent.getClassKey(calc_formula.target_column));
            }
            // if has has-many-table-row or has-many-form, only return child to 
            let $closest = $trigger.closest('.has-many-table-row,.has-many-form');
            if (hasValue($closest)) {
                return $closest.find(Exment.CommonEvent.getClassKey(calc_formula.target_column));
                ;
            }
            // get to list. if 1:n form and target is n and trigger is 1, $tos is multiple.
            return $targetBox.find(Exment.CommonEvent.getClassKey(calc_formula.target_column));
        }
        /**
         * validate formula string
         * @param formula
         */
        static validateMathFormula(formula) {
            try {
                if (!hasValue(formula)) {
                    return false;
                }
                let result = math.evaluate(formula);
                return true;
            }
            catch (e) {
                return false;
            }
        }
        /** A person changed a field: the calculations of each field are counted from here. */
        static resetLoopConnt() {
            _a.counts = new WeakMap();
        }
        /**
         * Look at the submit of the form of this page when it has calculated columns, before every other
         * handler (the question, PJAX, the format of the numbers). Nothing is added to another form.
         */
        static setHoldSubmit() {
            const has = _a.allFormulas().length > 0;
            _a.calcForm = has ? Exment.CommonEvent.getDefaultBox().closest('form').get(0) : null;
            document.removeEventListener('submit', _a.holdSubmit, true);
            if (_a.calcForm) {
                document.addEventListener('submit', _a.holdSubmit, true);
            }
        }
        /** The formulas of every block of the form (setCalcEvent). */
        static allFormulas() {
            const formulas = [];
            for (let block_name in _a.calcDataList) {
                const blockData = _a.calcDataList[block_name] || {};
                formulas.push(...Object.values(blockData.calc_formulas || {}), ...Object.values(blockData.calc_counts || {}));
            }
            return formulas;
        }
        /**
         * The record a formula reads could not be read (the server ended with an error, the connection): the field keeps the
         * number it had, and so does everything that was typed. The user is told once, until a calculation succeeds or
         * the message is closed. Not when the server refused the record (no right to see it, deleted): typing again
         * would not help (408 and 429, too slow or too many, pass by waiting: told). Before a number is saved that was not worked out, holdSubmit() tells it too.
         */
        static tellNoAnswer(e) {
            const status = e.xhr ? e.xhr.status : null;
            if (!hasValue(_a.noAnswer) || (status >= 400 && status < 500 && status !== 408 && status !== 429) || (e.xhr && e.xhr.statusText === 'abort')) {
                return;
            }
            // a firewall: its own message
            if (e.xhr && Exment.CommonEvent.isBlockedAnswer(e.xhr)) {
                return;
            }
            if (hasValue(_a.$noAnswer) && _a.$noAnswer.is(':visible')) {
                return;
            }
            _a.takeAway(_a.$told);
            _a.$told = null;
            // it stays until it is closed, not longer than the page
            $(document).off('.exment_calc_told').on('pjax:start.exment_calc_told', _a.closeNoAnswer)
                // the row that failed was deleted (hidden after this event): nothing is missing any more
                .on('admin_hasmany_row_change.exment_calc_told', () => {
                setTimeout(() => {
                    if (_a.failedKeys().length === 0) {
                        _a.closeNoAnswer();
                    }
                }, 0);
            });
            _a.$noAnswer = toastr.error(_a.noAnswer, '', { timeOut: 0, extendedTimeOut: 0, closeButton: true });
        }
        static closeNoAnswer() {
            _a.takeAway(_a.$noAnswer);
            _a.$noAnswer = null;
        }
        /**
         * A message taken away at once: toastr.clear() fades it out for a second (two messages side by side), and one with the
         * pointer above it comes back.
         */
        static takeAway($message) {
            if (hasValue($message)) {
                $message.stop(true, true).hide();
                toastr.remove($message);
            }
        }
        /** The columns with a field whose calculation failed (not of a row removed since). */
        static failedKeys() {
            const keys = [];
            _a.failed.forEach((key, field) => {
                const row = $(field).closest('.has-many-table-row,.has-many-form').get(0);
                if (document.contains(field) && !(row && row.style.display === 'none') && keys.indexOf(key) < 0) {
                    keys.push(key);
                }
            });
            return keys;
        }
        /**
         * Whether a calculation that failed, or has not ended, leaves an old number that is saved: in a
         * column the server does not work out itself ("by_server", CalcService::isWorkedOutByServer), or
         * in one calculated from it.
         */
        static leavesOldNumber() {
            const formulas = _a.allFormulas();
            const keys = _a.failedKeys().concat(Object.keys(_a.calculating).filter(key => _a.calculating[key] > 0));
            // only a value another column fills in is waited for: every column may be calculated from it
            if (keys.length === 0) {
                return Exment.WebApi.isWaiting() && formulas.some(formula => !formula.by_server);
            }
            for (let i = 0; i < keys.length; i++) {
                for (const formula of formulas) {
                    const target = _a.columnKey(formula.target_block, formula.target_column);
                    if (target === keys[i] && !formula.by_server) {
                        return true;
                    }
                    if (hasValue(formula.trigger_column) && _a.columnKey(formula.trigger_block, formula.trigger_column) === keys[i] && keys.indexOf(target) < 0) {
                        keys.push(target);
                    }
                }
            }
            return false;
        }
        /**
         * A form sent while a calculation is still going on (the save button right after a number was
         * typed): it is held until the calculations have ended, and then sent once, with the same button.
         * When one failed or takes too long, the user is told, unless the server works the numbers out
         * itself; pressed once more, the form is sent as it is. Nothing changes for a form with no
         * calculation going on.
         */
        static holdSubmit(ev) {
            const form = ev.target;
            if (form !== _a.calcForm || _a.sendingForm === form) {
                return;
            }
            const waits = _a.waitingForm === form;
            const open = Exment.WebApi.isWaiting() || _a.failedKeys().length > 0;
            if (!waits && !open) {
                return;
            }
            // told already, and nothing was calculated since
            if (!waits && _a.toldForm === form && _a.toldAt === Exment.WebApi.tracked) {
                _a.toldForm = null;
                return;
            }
            ev.preventDefault();
            ev.stopImmediatePropagation();
            // pressed again while it waits: sent once
            if (waits) {
                return;
            }
            _a.waitingForm = form;
            const submitter = ev.submitter;
            const buttons = $(form).find(':submit:enabled').prop('disabled', true);
            const start = Date.now();
            const send = () => {
                if (form.isConnected && Exment.WebApi.isWaiting() && Date.now() - start < _a.SUBMIT_WAIT) {
                    setTimeout(send, 20);
                    return;
                }
                _a.waitingForm = null;
                buttons.prop('disabled', false);
                // another page was opened meanwhile
                if (!form.isConnected) {
                    return;
                }
                if (_a.leavesOldNumber()) {
                    _a.toldForm = form;
                    _a.toldAt = Exment.WebApi.tracked;
                    // in place of the message of tellNoAnswer(): this one says what saving does now
                    _a.closeNoAnswer();
                    _a.$told = toastr.warning(_a.notEnded, '', { timeOut: 10000 });
                    return;
                }
                _a.sendingForm = form;
                try {
                    if (typeof form.requestSubmit === 'function') {
                        form.requestSubmit(submitter && form.contains(submitter) ? submitter : undefined);
                    }
                    else {
                        $(form).trigger('submit');
                    }
                }
                finally {
                    _a.sendingForm = null;
                }
            };
            setTimeout(send, 20);
        }
    }
    _a = CalcEvent;
    CalcEvent.calcDataList = [];
    CalcEvent.showLoopError = false;
    /**
     * Set calc event
     *
     * notEnded: what the user is told when a form is sent and a calculation has not ended (holdSubmit)
     * noAnswer: what the user is told when the record a calculation reads could not be read (tellNoAnswer)
     */
    CalcEvent.setCalcEvent = (datalist, columns = [], notEnded = '', noAnswer = '') => {
        _a.calcDataList = datalist;
        _a.failed = new Map();
        _a.totals = {};
        _a.models = {};
        _a.calculating = {};
        Exment.WebApi.forgetWaiting();
        _a.notEnded = notEnded;
        _a.noAnswer = noAnswer;
        _a.closeNoAnswer();
        _a.setHoldSubmit();
        // reset calc event
        $(document).off('change.exment_calc').off('click.exment_calc_plusminus');
        // +/- buttons of a number field (bootstrapNumber): they set the value from the script, so the
        // browser fires no change event and the calc formulas that use the field were not recalculated
        // (typing a value was). Fire 'change' on the field once per click, like typing does; the
        // 'change.exment_calc' events below then calculate each formula once. Also in the rows of a
        // child table (the event is on the document, so rows added later are covered too).
        $(document).on('click.exment_calc_plusminus', '.input-group-btn > .btn', {}, (ev) => {
            let $input = $(ev.currentTarget).closest('.input-group').children('input.initialized');
            if ($input.length !== 1 || !hasValue($input.val())) {
                return;
            }
            _a.resetLoopConnt();
            $input.trigger('change');
        });
        // get block_name
        for (let block_name in datalist) {
            let blockData = _a.calcDataList[block_name];
            if (!hasValue(blockData)) {
                continue;
            }
            // set calc event
            for (let calc_formula_key in blockData.calc_formulas) {
                let calc_formula = blockData.calc_formulas[calc_formula_key];
                let $triggerBox = Exment.CommonEvent.getBlockElement(calc_formula.trigger_block);
                $triggerBox.on('change.exment_calc', Exment.CommonEvent.getClassKey(calc_formula.trigger_column), { calc_formula: calc_formula }, async (ev) => {
                    if (ev.originalEvent && ev.originalEvent.isTrusted) {
                        _a.resetLoopConnt();
                    }
                    await _a.setCalc(ev.data.calc_formula, $(ev.target), columns);
                });
                // set event for row add remove event to child block if type is parent
                if (calc_formula.type == 'parent') {
                    let $targetBoxChild = Exment.CommonEvent.getBlockElement(calc_formula.target_block);
                    $targetBoxChild.on('admin_hasmany_row_change', '.add.btn, .remove.btn', { data: blockData, calc_formula: calc_formula }, async (ev) => {
                        await _a.setCalc(ev.data.calc_formula, $(ev.target), columns);
                    });
                }
                // set event for row add remove event to child block if type is summary
                if (calc_formula.type == 'sum' || calc_formula.type == 'summary') {
                    let $triggerBoxChild = Exment.CommonEvent.getBlockElement(calc_formula.trigger_block);
                    $triggerBoxChild.on('admin_hasmany_row_change', '.add.btn, .remove.btn', { data: blockData, calc_formula: calc_formula }, async (ev) => {
                        await _a.setCalc(ev.data.calc_formula, $(ev.target), columns);
                    });
                }
            }
            // count event
            for (let child_relation_key in blockData.calc_counts) {
                let calc_count = blockData.calc_counts[child_relation_key];
                let box = Exment.GetBox.make();
                let $childbox = box.getBox().find('.hasmanyblock-' + calc_count.child_relation_name);
                // add laravel-admin row plusminus event
                $childbox.on('admin_hasmany_row_change', '.add.btn, .remove.btn', { calc_count: calc_count }, async (ev) => {
                    await _a.setCalc(ev.data.calc_count, $(ev.target), columns);
                });
            }
        }
    };
    /** The columns being calculated (with how many times). */
    CalcEvent.calculating = {};
    /** The number of the last calculation started, and the last one of each field. */
    CalcEvent.started = 0;
    CalcEvent.latest = new WeakMap();
    /** The fields whose last calculation failed, and their column. */
    CalcEvent.failed = new Map();
    /** How many calculations led to the one going on (a value it sets starts the next one). */
    CalcEvent.depth = 0;
    /** How many times each field of a row was calculated since the last change of a person. */
    CalcEvent.counts = new WeakMap();
    /** The totals about to be calculated (setCalc). */
    CalcEvent.totals = {};
    /** The records of other tables being read (findModel). */
    CalcEvent.models = {};
    /** The form with calculated columns on this page: only its submit is looked at (holdSubmit). */
    CalcEvent.calcForm = null;
    /** The longest time a form waits for its calculations before it is sent, in milliseconds. */
    CalcEvent.SUBMIT_WAIT = 10000;
    /** The form that waits to be sent, and the one sent now after it waited. */
    CalcEvent.waitingForm = null;
    CalcEvent.sendingForm = null;
    /** The form whose user was told that a calculation has not ended, and WebApi.tracked then. */
    CalcEvent.toldForm = null;
    CalcEvent.toldAt = 0;
    CalcEvent.notEnded = '';
    /** What is shown when a record could not be read, and the message shown now. */
    CalcEvent.noAnswer = '';
    CalcEvent.$noAnswer = null;
    /** The message of holdSubmit() shown last. Only one of the two is on the page. */
    CalcEvent.$told = null;
    Exment.CalcEvent = CalcEvent;
})(Exment || (Exment = {}));
