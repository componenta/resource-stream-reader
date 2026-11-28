# Чтение нативных потоков

[English documentation](README.md)

Чтение двоичных данных из открытых ресурсов потоков PHP с ограничениями размера. PHP 8.4+, без зависимостей времени выполнения.

```sh
composer require componenta/resource-stream-reader
```

Класс Componenta\Stdlib\ResourceStreamReader предоставляет следующие статические методы. Первый аргумент каждого метода — открытый читаемый ресурс PHP.

| Метод | Остальные аргументы | Результат |
| --- | --- | --- |
| read | ?int $maxBytes = null, ResourceStreamReadMode $mode = Auto | Полное содержимое с контролем лимита |
| readPrefix | int $maxBytes, ResourceStreamReadMode $mode = Auto | Не более указанного числа байтов |
| readRange | int $offset, int $length, ResourceStreamReadMode $mode = Auto | Абсолютный диапазон |
| readTail | int $length, ResourceStreamReadMode $mode = Auto | Последние байты; требуется SEEK_END |
| readChunks | int $chunkSize = 65536, ?int $maxBytes = null, ResourceStreamReadMode $mode = Auto, bool $readAhead = false | Генератор непустых блоков заданного размера, кроме последнего |
| readLines | ?int $maxBytes = null, ?int $maxLineBytes = null, ResourceStreamReadMode $mode = Auto | Генератор строк с сохранением LF и CRLF |

Auto читает перемещаемый поток с начала и восстанавливает позицию, иначе читает с текущей позиции. PreservePosition требует возможности позиционирования. Consume не восстанавливает позицию. Абсолютные операции всегда позиционируют поток.

Отрицательные размеры и неположительный размер блока отклоняются сразу. Генераторы проверяют ресурс и читают лениво. Ресурс принадлежит вызывающему коду: библиотека не закрывает его, не блокирует и не меняет режим работы. Не изменяйте поток параллельно с чтением. Позиция восстанавливается при исчерпании, ошибке или уничтожении генератора. Остановка цикла с сохранением ссылки откладывает восстановление.

Лимит полного чтения контролируется по фактическим байтам; для различения конца потока и превышения лимита возможна проверка одного дополнительного байта. Чтение префикса и диапазона не выходит за пределы длины. Абсолютное чтение зависит от поддержки позиционирования самим потоком. При readAhead=true небольшие блоки могут считываться заранее в буфер до 64 КиБ; по умолчанию это отключено. Построчное чтение может опережать выдачу строк. Пустое чтение без достижения конца потока приводит к ошибке; ожидания готовности и ограничения времени нет. Полное чтение накапливает данные, память ленивого чтения зависит от размера блока или самой длинной строки.

Ожидаемые ошибки реализуют ResourceStreamReadExceptionInterface. ResourceStreamReadException — ошибка чтения или ресурса; ResourceStreamSeekException — ошибка позиционирования; ResourceStreamPositionRestoreException сохраняет причину восстановления и прежнюю ошибку в readFailure; ResourceStreamReadSizeLimitException и ResourceStreamReadLineSizeLimitException содержат maxBytes и maxLineBytes. InvalidArgumentException обозначает неверные числовые аргументы.
