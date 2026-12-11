// Compiled only by types/tsconfig.json (not part of the build): the calls plugins make type-check
// against exment.d.ts. Never loaded in a browser.
function exmentDtsUsage(): void {
    Exment.CommonEvent.ShowSwal(admin_url('data/sample/1'), {
        title: 'Delete?',
        method: 'DELETE',
        confirm: 'OK',
        cancel: 'Cancel',
        preConfirmValidate: (input) => hasValue(input) ? true : 'required',
    });
    $.ajax({ url: URLJoin(admin_url('api'), 'x'), type: 'POST' })
        .done((res: ExmentAjaxResponse) => Exment.CommonEvent.CallbackExmentAjax(res))
        .fail((xhr) => {
            if (!Exment.CommonEvent.isBlockedAnswer(xhr)) {
                Exment.CommonEvent.UndefinedError();
            }
        });
    Exment.ModalEvent.ShowModal($('#button'), admin_url('modal'), { id: 1 });
    Exment.ModalEvent.ShowModalHtml($('#button'), '<p>' + escHtml('a<b') + '</p>', 'Title');
    Exment.ModalEvent.enableSubmit($('#button'));
    const total: number = pInt('1,234') + pFloat('1.5');
    const flag: boolean = pBool('true') && isMatchString(comma(total), rmcomma('1,235.5'));
    const box: JQuery<HTMLElement> = Exment.GetBox.make().getBox();
    if (flag && box.length > 0 && selectedRows().length > 0) {
        Exment.CommonEvent.AddEvent();
    }
}
