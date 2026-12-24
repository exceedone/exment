namespace Exment {
    /** The record a formula reads was not answered: the answer of the server, or null when it was not a record. */
    class NoAnswer {
        constructor(public xhr: any) {}
    }

    /**
     * Execute culc event.
     * 
     * $formulaBox : Getting calc result box.
     * $triggerBox : Called event field box.
     * $targetBox : Set calc result field.
     */
    export class CalcEvent {
        private static calcDataList = [];
        private static showLoopError : boolean = false;

        /**
         * Set calc event
         *
         * notEnded: what the user is told when a form is sent and a calculation has not ended (holdSubmit)
         * noAnswer: what the user is told when the record a calculation reads could not be read (tellNoAnswer)
         */
        public static setCalcEvent = (datalist, columns = [], notEnded = '', noAnswer = '') => {
            CalcEvent.calcDataList = datalist;
            CalcEvent.failed = new Map();
            CalcEvent.totals = {};
            CalcEvent.models = {};
            CalcEvent.calculating = {};
            WebApi.forgetWaiting();
            CalcEvent.notEnded = notEnded;
            CalcEvent.noAnswer = noAnswer;
            CalcEvent.closeNoAnswer();
            CalcEvent.setHoldSubmit();

            // reset calc event
            $(document).off('change.exment_calc').off('click.exment_calc_plusminus');

            // +/- buttons of a number field (bootstrapNumber): they set the value from the script, so the
            // browser fires no change event and the calc formulas that use the field were not recalculated
            // (typing a value was). Fire 'change' on the field once per click, like typing does; the
            // 'change.exment_calc' events below then calculate each formula once. Also in the rows of a
            // child table (the event is on the document, so rows added later are covered too).
            $(document).on('click.exment_calc_plusminus', '.input-group-btn > .btn', {}, (ev) => {
                let $input = $(ev.currentTarget).closest('.input-group').children('input.initialized');
                if($input.length !== 1 || !hasValue($input.val())){
                    return;
                }
                CalcEvent.resetLoopConnt();
                $input.trigger('change');
            });

            // get block_name
            for(let block_name in datalist){
                let blockData = CalcEvent.calcDataList[block_name];
                if(!hasValue(blockData)){
                    continue;
                }
    
                // set calc event
                for(let calc_formula_key in blockData.calc_formulas){
                    let calc_formula = blockData.calc_formulas[calc_formula_key];

                    let $triggerBox = CommonEvent.getBlockElement(calc_formula.trigger_block);
                    $triggerBox.on('change.exment_calc', CommonEvent.getClassKey(calc_formula.trigger_column), { calc_formula: calc_formula }, async (ev) => {
                        if(ev.originalEvent && (ev.originalEvent as any).isTrusted){
                            CalcEvent.resetLoopConnt();
                        }
                        await CalcEvent.setCalc(ev.data.calc_formula, $(ev.target), columns);
                    });

                    // set event for row add remove event to child block if type is parent
                    if(calc_formula.type == 'parent'){
                        let $targetBoxChild = CommonEvent.getBlockElement(calc_formula.target_block);
                        $targetBoxChild.on('admin_hasmany_row_change', '.add.btn, .remove.btn', { data: blockData, calc_formula: calc_formula }, async (ev) => {
                            await CalcEvent.setCalc(ev.data.calc_formula, $(ev.target), columns);
                        });
                    }
                    // set event for row add remove event to child block if type is summary
                    if(calc_formula.type == 'sum' || calc_formula.type == 'summary'){
                        let $triggerBoxChild = CommonEvent.getBlockElement(calc_formula.trigger_block);
                        $triggerBoxChild.on('admin_hasmany_row_change', '.add.btn, .remove.btn', { data: blockData, calc_formula: calc_formula }, async (ev) => {
                            await CalcEvent.setCalc(ev.data.calc_formula, $(ev.target), columns);
                        });
                    }
                }
    
                // count event
                for(let child_relation_key in blockData.calc_counts){
                    let calc_count = blockData.calc_counts[child_relation_key];
                    let box = GetBox.make();
                    let $childbox = box.getBox().find('.hasmanyblock-' + calc_count.child_relation_name);
                    
                    // add laravel-admin row plusminus event
                    $childbox.on('admin_hasmany_row_change', '.add.btn, .remove.btn', { calc_count: calc_count }, async (ev) => {
                        await CalcEvent.setCalc(ev.data.calc_count, $(ev.target), columns);
                    });
                }
            }
        }
        

        /** The columns being calculated (with how many times). */
        private static calculating: { [key: string]: number } = {};

        /** The number of the last calculation started, and the last one of each field. */
        private static started = 0;
        private static latest = new WeakMap<Element, number>();

        /** The fields whose last calculation failed, and their column. */
        private static failed = new Map<Element, string>();

        /** How many calculations led to the one going on (a value it sets starts the next one). */
        private static depth = 0;

        /** How many times each field of a row was calculated since the last change of a person. */
        private static counts = new WeakMap<Element, number>();

        /** The totals about to be calculated (setCalc). */
        private static totals: { [key: string]: Promise<void> } = {};

        /** The records of other tables being read (findModel). */
        private static models: { [key: string]: any } = {};

        /** The key of a column of a block of the form. */
        private static columnKey(block: string, column: string): string {
            return (hasValue(block) ? block : 'default') + '/' + column;
        }

        /**
         * Calculate, counted as something the fields wait for (WebApi.isWaiting) until it has ended.
         *
         * What is calculated from all the rows, or in all the rows, is calculated once for the changes made
         * together (rows pasted, added or copied), when all of them are in.
         */
        private static setCalc(calc_formula, $trigger: JQuery<HTMLElement> = null, columns = []): Promise<void> {
            if (!hasValue(calc_formula)) {
                return Promise.resolve();
            }
            const depth = CalcEvent.depth + 1;
            const ofRow = ['sum', 'summary', 'count'].indexOf(calc_formula.type) < 0 && hasValue($trigger) && hasValue($trigger.closest('.has-many-table-row,.has-many-form'));
            if (ofRow) {
                return CalcEvent.start(calc_formula, $trigger, columns, depth, true);
            }

            const totals = CalcEvent.totals;
            const key = CalcEvent.columnKey(calc_formula.target_block, calc_formula.target_column);
            if (!totals[key]) {
                totals[key] = WebApi.track(new Promise<void>((resolve) => { setTimeout(resolve, 0); }).then(() => {
                    delete totals[key];
                    // another form is shown since (setCalcEvent)
                    if (totals !== CalcEvent.totals) {
                        return;
                    }
                    return CalcEvent.start(calc_formula, $trigger, columns, depth);
                }));
            }
            return totals[key];
        }

        /**
         * Start a calculation: count it, and keep in mind the fields it could not calculate.
         */
        private static async start(calc_formula, $trigger: JQuery<HTMLElement>, columns, depth: number, ofRow = false): Promise<void> {
            const key = CalcEvent.columnKey(calc_formula.target_block, calc_formula.target_column);
            // of this form: another one may be shown when the answer comes (setCalcEvent)
            const { calculating, failed } = CalcEvent;
            const no = ++CalcEvent.started;
            const $tos = CalcEvent.getTargetFields($trigger, CommonEvent.getBlockElement(calc_formula.target_block), calc_formula);
            const fields = $tos.toArray();
            fields.forEach(field => CalcEvent.latest.set(field, no));
            // two formulas of a row that lead to a third, and back: more of them each time
            if (ofRow) {
                if (!WebApi.isWaiting()) {
                    CalcEvent.resetLoopConnt();
                }
                fields.forEach(field => {
                    const count = (CalcEvent.counts.get(field) || 0) + 1;
                    CalcEvent.counts.set(field, count);
                    depth = Math.max(depth, count);
                });
            }
            calculating[key] = (calculating[key] || 0) + 1;
            try {
                await WebApi.track(CalcEvent.calculate(calc_formula, $tos, columns, depth, no));
                // not when a later one of the field was started: that one counts
                fields.filter(field => CalcEvent.latest.get(field) === no).forEach(field => failed.delete(field));
                if (CalcEvent.failedKeys().length === 0) {
                    CalcEvent.closeNoAnswer();
                }
            } catch (e) {
                fields.filter(field => CalcEvent.latest.get(field) === no).forEach(field => failed.set(field, key));
                if (!(e instanceof NoAnswer)) {
                    throw e;
                }
                // not of the form before
                if (failed === CalcEvent.failed) {
                    CalcEvent.tellNoAnswer(e);
                }
            } finally {
                calculating[key]--;
            }
        }

        /**
         * The record of another table a formula reads. The same record asked for by many rows at once is
         * read once.
         */
        private static findModel(table_name, value) {
            const models = CalcEvent.models;
            const key = table_name + '/' + value;
            if (!models[key]) {
                models[key] = Promise.resolve(CommonEvent.findModel(table_name, value)).then((model) => {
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
        private static async calculate(calc_formula, $tos: JQuery<HTMLElement>, columns, depth: number, no: number) {
            // a formula that leads to itself: each calculation sets a value that starts the next one
            if(depth > 100){
                if(!CalcEvent.showLoopError){
                    alert('calc loop count is over 100. Please check calc setting.');
                    CalcEvent.showLoopError = true;
                }
                throw 'calc loop count is over 100. Please check calc setting.';
            }
            // console.log("---------------------------");

            let $targetBoxs = CommonEvent.getBlockElement(calc_formula.target_block);

            let force_caculate = false;
            // loop for calc target.
            for(let j = 0; j < $tos.length; j++){
                let $to = $tos.eq(j);
                if (columns[calc_formula.target_block]) {
                    for (let column of columns[calc_formula.target_block]) {
                        if(column == $to[0].id) {
                            force_caculate = true;
                        }
                    }                    
                }
                for (let i = 0; i < calc_formula.formulas.length; i++) {
                    
                    let formula = calc_formula.formulas[i];
                    // for creating array contains object "value0" and "calc_type" and "value1".
                    let formula_string = formula.formula_string;
                    if(!hasValue(formula_string)){
                        continue;
                    }
    
                    // console.log($to);

                    // get options 
                    let options = formula.params;
                    let $targetBox = CalcEvent.getBlockByField($to, $targetBoxs);
                    let precision = await CalcEvent.executeCalc(formula_string, options, $targetBox, force_caculate);
                    // a later calculation of this field was started meanwhile: its result counts
                    if (CalcEvent.latest.get($to[0]) !== no) {
                        continue;
                    }
                    const before = CalcEvent.depth;
                    CalcEvent.depth = depth;
                    try {
                        CommonEvent.setValue($to, precision);
                    } finally {
                        CalcEvent.depth = before;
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
        public static async executeCalc(formula_string, params, $targetBox: JQuery<HTMLElement>, force_caculate = false) : Promise<any>{

            let notCalc = false;
            for (let j = 0; j < params.length; j++) {
                let val: any = 0;
                // calc option
                let param = params[j];
                

                // when dynamic value, get value
                if (param.type == 'dynamic') {
                    val = rmcomma($targetBox.find(CommonEvent.getClassKey(param.formula_column)).val());
                    if (!hasValue(val)) {
                        if (force_caculate == true) {
                            val = 0;
                        } else {
                            notCalc = true;
                            break;
                        }
                    }
                }
                // when summary value, get value
                else if (param.type == 'summary' || param.type == 'sum') {
                    let sum_count = 0;
                    let box = GetBox.make();
                    box.getBox().find('.has-many-' + param.child_relation_name + '-form:visible, .has-many-table-' + param.child_relation_name + '-row:visible')
                        .find(CommonEvent.getClassKey(param.formula_column))
                        .each(function(){
                            if (hasValue($(this).val())) {
                                sum_count += pFloat($(this).val());
                            }
                    });
                    val = sum_count;
                }
                // when count value, get count
                else if (param.type == 'count') {
                    let box = GetBox.make();
                    val = box.getBox().find('.has-many-' + param.child_relation_name + '-form:visible, .has-many-table-' + param.child_relation_name + '-row:visible').length;
                    if (!hasValue(val)) {
                        val = 0;
                    }
                }
                // when select_table value, get value from table
                else if (param.type == 'select_table') {
                    // find select target table
                    let $select = $targetBox.find(CommonEvent.getClassKey(param.select_pivot_column));
                    let table_name = $select.data('target_table_name');
                    // get selected table model
                    let model = await CalcEvent.findModel(table_name, $select.val());
                    // get value
                    if (hasValue(model)) {
                        val = model['value'][param.formula_column];
                        if (!hasValue(val)) {
                            if (force_caculate == true) {
                                val = 0;
                            } else {
                                notCalc = true;
                                break;
                            }
                        }
                    } else {
                        if (force_caculate == true) {
                            val = 0;
                        } else {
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
                    if(hasValue($select)){
                        let table_name = $select.data('target_table_name');
                        // get selected table model
                        let model = await CalcEvent.findModel(table_name, $select.val());
                        // get value
                        if (hasValue(model)) {
                            val = model['value'][param.formula_column];
                            if (!hasValue(val)) {
                                if (force_caculate == true) {
                                    val = 0;
                                } else {
                                    notCalc = true;
                                    break;
                                }
                            }
                        } else {
                            if (force_caculate == true) {
                                val = 0;
                            } else {
                                notCalc = true;
                                break;
                            }
                        }
                    }
                    // if not parent id, almost 1:n form, so get parent form
                    else{
                        let $parentBox = CommonEvent.getBlockElement('');
                        val = rmcomma($parentBox.find(CommonEvent.getClassKey(param.formula_column)).val());
                        if (!hasValue(val)) {
                            if (force_caculate == true) {
                                val = 0;
                            } else {
                                notCalc = true;
                                break;
                            }
                        }
                    }
                }

                // replace value
                formula_string = formula_string.replace(param.key, val);
            }

            if(notCalc){
                return null;
            }

            let result = math.evaluate(formula_string);
            if(result === Infinity || result === -Infinity || result === (NaN as number)){
                return null;
            }

            return result;
        }


        /**
         * Get form block erea by event element. (hasmany or default form)
         * @param $target event called target
         */
        private static getBlockByField($target : JQuery<HTMLElement>, $parent : JQuery<HTMLElement>) : JQuery<HTMLElement>{
            // if has has-many-table-row or has-many-form, get parent 
            let $closest = $target.closest('.has-many-table-row,.has-many-form');
            if(hasValue($closest)){
                return $closest;
            }

            if(hasValue($parent)){
                return $parent;
            }
            return CommonEvent.getDefaultBox();
        }


        /**
         * Get target field. 
         * (1) calc_formula is summary or count, return parent.
         * (2) form is 1:n and trigger is n, return closest child.
         * (3) form is 1:n and trigger is 1, return children item.
         * (4) Otherwise, return 1.
         */
        private static getTargetFields($trigger : JQuery<HTMLElement>, $targetBox : JQuery<HTMLElement>, calc_formula) : JQuery<HTMLElement>{
            if(calc_formula.type == 'sum' || calc_formula.type == 'summary' || calc_formula.type == 'count'){
                return CommonEvent.getDefaultBox().find(CommonEvent.getClassKey(calc_formula.target_column));
            }
            
            // if has has-many-table-row or has-many-form, only return child to 
            let $closest = $trigger.closest('.has-many-table-row,.has-many-form');
            if(hasValue($closest)){
                return $closest.find(CommonEvent.getClassKey(calc_formula.target_column));;
            }

            // get to list. if 1:n form and target is n and trigger is 1, $tos is multiple.
            return $targetBox.find(CommonEvent.getClassKey(calc_formula.target_column));
        }


        /**
         * validate formula string
         * @param formula 
         */
        public static validateMathFormula(formula) : boolean {
            try{
                if(!hasValue(formula)){
                    return false;
                }

                let result = math.evaluate(formula);
                return true;
            }catch(e){
                return false;
            }
        }


        /** A person changed a field: the calculations of each field are counted from here. */
        public static resetLoopConnt(){
            CalcEvent.counts = new WeakMap();
        }


        /** The form with calculated columns on this page: only its submit is looked at (holdSubmit). */
        private static calcForm: HTMLFormElement = null;

        /**
         * Look at the submit of the form of this page when it has calculated columns, before every other
         * handler (the question, PJAX, the format of the numbers). Nothing is added to another form.
         */
        private static setHoldSubmit() {
            const has = CalcEvent.allFormulas().length > 0;
            CalcEvent.calcForm = has ? CommonEvent.getDefaultBox().closest('form').get(0) as HTMLFormElement : null;
            document.removeEventListener('submit', CalcEvent.holdSubmit, true);
            if (CalcEvent.calcForm) {
                document.addEventListener('submit', CalcEvent.holdSubmit, true);
            }
        }

        /** The formulas of every block of the form (setCalcEvent). */
        private static allFormulas(): any[] {
            const formulas = [];
            for (let block_name in CalcEvent.calcDataList) {
                const blockData = CalcEvent.calcDataList[block_name] || {};
                formulas.push(...Object.values(blockData.calc_formulas || {}), ...Object.values(blockData.calc_counts || {}));
            }
            return formulas;
        }

        /** The longest time a form waits for its calculations before it is sent, in milliseconds. */
        private static readonly SUBMIT_WAIT = 10000;

        /** The form that waits to be sent, and the one sent now after it waited. */
        private static waitingForm: HTMLFormElement = null;
        private static sendingForm: HTMLFormElement = null;

        /** The form whose user was told that a calculation has not ended, and WebApi.tracked then. */
        private static toldForm: HTMLFormElement = null;
        private static toldAt = 0;
        private static notEnded = '';

        /** What is shown when a record could not be read, and the message shown now. */
        private static noAnswer = '';
        private static $noAnswer: JQuery = null;

        /** The message of holdSubmit() shown last. Only one of the two is on the page. */
        private static $told: JQuery = null;

        /**
         * The record a formula reads could not be read (the server ended with an error, the connection): the field keeps the
         * number it had, and so does everything that was typed. The user is told once, until a calculation succeeds or
         * the message is closed. Not when the server refused the record (no right to see it, deleted): typing again
         * would not help (408 and 429, too slow or too many, pass by waiting: told). Before a number is saved that was not worked out, holdSubmit() tells it too.
         */
        private static tellNoAnswer(e: NoAnswer) {
            const status = e.xhr ? e.xhr.status : null;
            if (!hasValue(CalcEvent.noAnswer) || (status >= 400 && status < 500 && status !== 408 && status !== 429) || (e.xhr && e.xhr.statusText === 'abort')) {
                return;
            }
            // a firewall: its own message
            if (e.xhr && CommonEvent.isBlockedAnswer(e.xhr)) {
                return;
            }
            if (hasValue(CalcEvent.$noAnswer) && CalcEvent.$noAnswer.is(':visible')) {
                return;
            }
            CalcEvent.takeAway(CalcEvent.$told);
            CalcEvent.$told = null;
            // it stays until it is closed, not longer than the page
            $(document).off('.exment_calc_told').on('pjax:start.exment_calc_told', CalcEvent.closeNoAnswer)
                // the row that failed was deleted (hidden after this event): nothing is missing any more
                .on('admin_hasmany_row_change.exment_calc_told', () => {
                    setTimeout(() => {
                        if (CalcEvent.failedKeys().length === 0) {
                            CalcEvent.closeNoAnswer();
                        }
                    }, 0);
                });
            CalcEvent.$noAnswer = toastr.error(CalcEvent.noAnswer, '', { timeOut: 0, extendedTimeOut: 0, closeButton: true });
        }

        private static closeNoAnswer() {
            CalcEvent.takeAway(CalcEvent.$noAnswer);
            CalcEvent.$noAnswer = null;
        }

        /**
         * A message taken away at once: toastr.clear() fades it out for a second (two messages side by side), and one with the
         * pointer above it comes back.
         */
        private static takeAway($message: JQuery) {
            if (hasValue($message)) {
                $message.stop(true, true).hide();
                toastr.remove($message);
            }
        }

        /** The columns with a field whose calculation failed (not of a row removed since). */
        private static failedKeys(): string[] {
            const keys = [];
            CalcEvent.failed.forEach((key, field) => {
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
        private static leavesOldNumber(): boolean {
            const formulas = CalcEvent.allFormulas();
            const keys = CalcEvent.failedKeys().concat(Object.keys(CalcEvent.calculating).filter(key => CalcEvent.calculating[key] > 0));
            // only a value another column fills in is waited for: every column may be calculated from it
            if (keys.length === 0) {
                return WebApi.isWaiting() && formulas.some(formula => !formula.by_server);
            }
            for (let i = 0; i < keys.length; i++) {
                for (const formula of formulas) {
                    const target = CalcEvent.columnKey(formula.target_block, formula.target_column);
                    if (target === keys[i] && !formula.by_server) {
                        return true;
                    }
                    if (hasValue(formula.trigger_column) && CalcEvent.columnKey(formula.trigger_block, formula.trigger_column) === keys[i] && keys.indexOf(target) < 0) {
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
        public static holdSubmit(ev: Event) {
            const form = ev.target as HTMLFormElement;
            if (form !== CalcEvent.calcForm || CalcEvent.sendingForm === form) {
                return;
            }
            const waits = CalcEvent.waitingForm === form;
            const open = WebApi.isWaiting() || CalcEvent.failedKeys().length > 0;
            if (!waits && !open) {
                return;
            }
            // told already, and nothing was calculated since
            if (!waits && CalcEvent.toldForm === form && CalcEvent.toldAt === WebApi.tracked) {
                CalcEvent.toldForm = null;
                return;
            }
            ev.preventDefault();
            ev.stopImmediatePropagation();
            // pressed again while it waits: sent once
            if (waits) {
                return;
            }

            CalcEvent.waitingForm = form;
            const submitter = (ev as SubmitEvent).submitter;
            const buttons = $(form).find(':submit:enabled').prop('disabled', true);
            const start = Date.now();
            const send = () => {
                if (form.isConnected && WebApi.isWaiting() && Date.now() - start < CalcEvent.SUBMIT_WAIT) {
                    setTimeout(send, 20);
                    return;
                }
                CalcEvent.waitingForm = null;
                buttons.prop('disabled', false);
                // another page was opened meanwhile
                if (!form.isConnected) {
                    return;
                }
                if (CalcEvent.leavesOldNumber()) {
                    CalcEvent.toldForm = form;
                    CalcEvent.toldAt = WebApi.tracked;
                    // in place of the message of tellNoAnswer(): this one says what saving does now
                    CalcEvent.closeNoAnswer();
                    CalcEvent.$told = toastr.warning(CalcEvent.notEnded, '', { timeOut: 10000 });
                    return;
                }
                CalcEvent.sendingForm = form;
                try {
                    if (typeof form.requestSubmit === 'function') {
                        form.requestSubmit(submitter && form.contains(submitter) ? submitter : undefined);
                    } else {
                        $(form).trigger('submit');
                    }
                } finally {
                    CalcEvent.sendingForm = null;
                }
            };
            setTimeout(send, 20);
        }

    }
}
