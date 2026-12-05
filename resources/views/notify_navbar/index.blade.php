{{-- The list of the notifications (NotifyNavbarController::index). On a phone each row is a card. --}}
<style>
.exm-notify-list .exm-notify-more { display: none; }
@media (max-width: 767px) {
    .exm-notify-list .table-responsive { overflow-x: visible; }
    .exm-notify-list table, .exm-notify-list tbody, .exm-notify-list tr, .exm-notify-list td { display: block; width: 100% !important; max-width: 100% !important; }
    .exm-notify-list thead { display: none; }
    .exm-notify-list tbody tr { position: relative; border: 1px solid rgba(0, 0, 0, .125); border-radius: 8px; margin: 0 0 10px; padding: 10px 12px; }
    .exm-notify-list tbody td { border: 0 !important; padding: 2px 0 !important; min-width: 0 !important; white-space: normal !important; overflow-wrap: anywhere; }
    /* the subject first and large, the state, the table and the date small under it */
    .exm-notify-list tbody tr { display: flex; flex-wrap: wrap; align-items: center; column-gap: 10px; }
    .exm-notify-list tbody td.column-notify_subject { order: -1; font-size: 15px; font-weight: 600; }
    .exm-notify-list tbody td.column-read_flg,
    .exm-notify-list tbody td.column-parent_type,
    .exm-notify-list tbody td.column-created_at { width: auto !important; font-size: 12px; opacity: .75; }
    .exm-notify-list tbody td.column-__row_selector__ { position: absolute; top: 8px; right: 10px; width: auto !important; }
    .exm-notify-list tbody td.column-__row_selector__ input[type="checkbox"] { width: 22px; height: 22px; }
    .exm-notify-list tbody tr:has(td.column-__row_selector__) td.column-notify_subject { padding-right: 36px !important; }
    .exm-notify-list .exm-notify-subject { display: block; }
    /* targets large enough for a finger */
    .exm-notify-list .exm-notify-more { display: block; width: 100%; margin-top: 8px; padding: 10px 12px; font-size: 14px; font-weight: normal; }
    .exm-notify-list tbody td.column-__actions__ { order: 10; width: 100% !important; }
    .exm-notify-list tbody td.column-__actions__ a { display: inline-block; min-width: 44px; min-height: 44px; padding: 12px; text-align: center; }
    /* the tools and the pager wrap instead of going out of the screen */
    .exm-notify-list .box-header { display: flex; flex-wrap: wrap; gap: 6px; }
    .exm-notify-list .box-header .pull-right { float: none !important; }
    .exm-notify-list .box-footer .pagination { flex-wrap: wrap; }
    .exm-notify-list .box-footer .pagination a, .exm-notify-list .box-footer .pagination span { min-width: 40px; min-height: 40px; }
}
</style>
<div class="exm-notify-list">
    {!! $grid->render() !!}
</div>
