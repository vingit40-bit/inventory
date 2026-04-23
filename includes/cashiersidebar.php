<?php
$cashierNavActive = $cashierNavActive ?? '';

function cashierSidebarLinkClass($key)
{
    global $cashierNavActive;
    if ($cashierNavActive === $key) {
        return 'flex items-center gap-3 px-4 py-3 rounded-xl bg-blue-50 text-blue-600 transition-all';
    }

    return 'flex items-center gap-3 px-4 py-3 rounded-xl text-gray-700 hover:bg-blue-50 hover:text-blue-600 transition-all';
}
?>
<div id="sidebar" class="sidebar fixed top-0 left-0 h-full w-64 bg-white shadow-2xl z-50 flex flex-col">
    <div class="p-4 bg-blue-600 text-white flex items-center justify-between">
        <h2 class="text-lg font-semibold">Menu</h2>
        <button id="closeSidebar" class="p-1 hover:bg-blue-700 rounded-lg">
            <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>
            </svg>
        </button>
    </div>
    <nav class="flex-1 p-4 space-y-2">
        <a href="cashierdb.php" class="<?php echo cashierSidebarLinkClass('pos'); ?>">
            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 3h2l.4 2M7 13h10l4-8H5.4M7 13L5.4 5M7 13l-2.293 2.293c-.63.63-.184 1.707.707 1.707H17m0 0a2 2 0 100 4 2 2 0 000-4zm-8 2a2 2 0 11-4 0 2 2 0 014 0z"></path>
            </svg>
            POS System
        </a>
        <a href="cashierinventory.php" class="<?php echo cashierSidebarLinkClass('inventory'); ?>">
            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4"></path>
            </svg>
            Inventory
        </a>
        <a href="credits.php" class="<?php echo cashierSidebarLinkClass('credits'); ?>">
            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path>
            </svg>
            Credits / Utang
        </a>
    </nav>
    <div class="p-4 border-t">
        <a href="../features/logout.php" class="block px-4 py-3 rounded-xl text-red-600 hover:bg-red-50">Logout</a>
    </div>
</div>
