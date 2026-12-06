<?php

namespace Exceedone\Exment\Controllers;

use Exceedone\Exment\Services\MenuFavorites;
use Illuminate\Http\Request;

/**
 * The star of an item of the left menu (ISS00357): put on or taken off by the login user. Answers
 * with the favorites drawn again. While the feature is off, the URL is not there (Features).
 */
class MenuFavoriteController extends AdminControllerBase
{
    public function toggle(Request $request): \Illuminate\Http\JsonResponse
    {
        if (!MenuFavorites::on()) {
            abort(404);
        }
        $request->validate(['id' => 'required|integer|min:1']);
        try {
            $favorite = MenuFavorites::toggle(intval($request->get('id')));
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        return response()->json([
            'favorite' => $favorite,
            'ids' => MenuFavorites::ids(),
            'html' => view('exment::menu_favorites.items', ['items' => MenuFavorites::items()])->render(),
        ]);
    }
}
