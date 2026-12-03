<?php

function ensure_inscricao_medicamento_column(mysqli $conn): void
{
    $result = $conn->query("SHOW COLUMNS FROM inscricoes LIKE 'descricao_medicamento'");
    $exists = $result->num_rows > 0;
    $result->free();

    if (!$exists) {
        try {
            if (!$conn->query('ALTER TABLE inscricoes ADD COLUMN descricao_medicamento TEXT NULL AFTER medicamento_controlado')) {
                throw new RuntimeException('Não foi possível adicionar a coluna descricao_medicamento: ' . $conn->error);
            }
        } catch (mysqli_sql_exception $exception) {
            $result = $conn->query("SHOW COLUMNS FROM inscricoes LIKE 'descricao_medicamento'");
            $wasAddedConcurrently = $result->num_rows > 0;
            $result->free();
            if (!$wasAddedConcurrently) {
                throw $exception;
            }
        }
    }
}
