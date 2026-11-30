<?php
/*
 * Сведения о последней версии приложения.
 * GET /update.php?current=1.3.1
 *
 * Ответ: {"app":"AndrozonTV","version":"1.3.1","url":"","notes":""}
 * Приложение сравнивает version со своей версией и показывает подсказку.
 */

require __DIR__ . '/lib.php';

json_out(update_info());
