<?php

require __DIR__.'/../vendor/autoload.php';

$dotenv = Dotenv\Dotenv::createUnsafeImmutable(__DIR__.'/..');
$dotenv->load();

// Configurações de conexão com o banco de dados
$servername = env('DB_HOST');
$username = env('DB_USERNAME');
$password = env('DB_PASSWORD');
$dbname = env('DB_DATABASE');

// Definir a data inicial para o início do dia atual (00:00:00)
$startDate = date('Y-m-d 00:00:00');

// Definir a data final para o final do dia atual (23:59:59)
$endDate = date('Y-m-d 23:59:59');

// Verificar se foram enviados parâmetros de filtro de data via POST
if ($_SERVER["REQUEST_METHOD"] == "POST") {
    $startDate = $_POST["start_date"] . " 00:00:00";
    $endDate = $_POST["end_date"] . " 23:59:59";
}

// Estabelecer a conexão com o banco de dados
$conn = new mysqli($servername, $username, $password, $dbname);

// Verificar a conexão
if ($conn->connect_error) {
    die("Falha na conexão com o banco de dados: " . $conn->connect_error);
}

// Consulta SQL com junção de tabelas (affiliate_histories e users)
$sql = "SELECT ah.inviter, u.name AS inviter_name, 
               COUNT(DISTINCT ah.user_id) AS total_registrations,
               SUM(ah.deposited_amount) AS total_deposited_amount, 
               SUM(CASE WHEN ah.status = 1 THEN 1 ELSE 0 END) AS total_status_1
        FROM affiliate_histories AS ah
        INNER JOIN users AS u ON ah.inviter = u.id
        WHERE ah.created_at BETWEEN ? AND ?";

if (isset($_POST['search']) && !empty($_POST['search'])) {
    $searchTerm = '%' . $_POST['search'] . '%';
    $sql .= " AND u.name LIKE ?";
}

$sql .= " GROUP BY ah.inviter ORDER BY total_deposited_amount DESC";

$stmt = $conn->prepare($sql);
if ($stmt === false) {
    die("Erro na preparação da consulta: " . $conn->error);
}

if (isset($_POST['search']) && !empty($_POST['search'])) {
    $stmt->bind_param('sss', $startDate, $endDate, $searchTerm);
} else {
    $stmt->bind_param('ss', $startDate, $endDate);
}

$stmt->execute();
$result = $stmt->get_result();
?>

<!DOCTYPE html>
<html lang="pt-br">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard de Histórico de Afiliados</title>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;600&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.3/css/all.min.css">
    <style>
        body {
            font-family: 'Poppins', sans-serif;
            padding: 20px;
            background-color: #121212;
            color: #E0E0E0;
            margin: 0;
            display: flex;
            flex-direction: column;
            align-items: center;
        }
        h2 {
            text-align: center;
            margin-bottom: 20px;
            color: #f0601e;
            font-size: 2.5em;
            font-weight: 600;
        }
        .filter-box {
            margin-bottom: 20px;
            display: flex;
            flex-wrap: wrap;
            justify-content: space-around;
            align-items: center;
            background-color: #1E1E1E;
            padding: 20px;
            border-radius: 10px;
            box-shadow: 0 4px 6px rgba(0, 0, 0, 0.1);
            width: 100%;
            max-width: 1200px;
        }
        .filter-item {
            margin: 10px;
            display: flex;
            flex-direction: column;
            align-items: flex-start;
        }
        .filter-item label {
            font-weight: 600;
            color: #9E9E9E;
            margin-bottom: 5px;
        }
        .filter-item input[type="date"],
        .filter-item input[type="text"] {
            padding: 10px;
            border: 1px solid #555555;
            border-radius: 5px;
            font-size: 16px;
            outline: none;
            transition: border-color 0.3s ease;
            background-color: #2E2E2E;
            color: #E0E0E0;
            width: 250px;
        }
        .filter-item input[type="date"]:focus,
        .filter-item input[type="text"]:focus {
            border-color: #f0601e;
        }
        .filter-item button {
            background-color: #f0601e;
            color: #ffffff;
            border: none;
            cursor: pointer;
            padding: 10px 20px;
            font-size: 16px;
            border-radius: 5px;
            transition: background-color 0.3s ease;
            align-self: center;
            margin-top: 10px;
        }
        .filter-item button:hover {
            background-color: #d8531a;
        }
        .filter-item button i {
            margin-right: 8px;
        }
        table {
            width: 100%;
            border-collapse: collapse;
            background-color: #1E1E1E;
            box-shadow: 0 4px 8px rgba(0, 0, 0, 0.1);
            border-radius: 10px;
            overflow: hidden;
            margin-top: 20px;
            max-width: 1200px;
        }
        table th, table td {
            padding: 12px 20px;
            text-align: left;
        }
        table th {
            background-color: #f0601e;
            color: #ffffff;
            cursor: pointer;
            position: sticky;
            top: 0;
        }
        table tbody tr:nth-child(even) {
            background-color: #2E2E2E;
        }
        table tbody tr:hover {
            background-color: #3E3E3E;
        }
        @media (max-width: 768px) {
            .filter-item {
                flex: 1 1 100%;
                margin: 5px 0;
            }
            table {
                font-size: 14px;
            }
        }
    </style>
</head>
<body>
    <h2>Dashboard de Histórico de Afiliados</h2>

    <form method="POST" class="filter-box">
        <div class="filter-item">
            <label for="start_date">Data Inicial:</label>
            <input type="date" id="start_date" name="start_date" value="<?php echo isset($_POST['start_date']) ? $_POST['start_date'] : date('Y-m-d'); ?>">
        </div>
        <div class="filter-item">
            <label for="end_date">Data Final:</label>
            <input type="date" id="end_date" name="end_date" value="<?php echo isset($_POST['end_date']) ? $_POST['end_date'] : date('Y-m-d'); ?>">
        </div>
        <div class="filter-item">
            <label for="search">Pesquisar Afiliado:</label>
            <input type="text" id="search" name="search" placeholder="Digite o nome do afiliado..." value="<?php echo isset($_POST['search']) ? $_POST['search'] : ''; ?>">
        </div>
        <div class="filter-item">
            <button type="submit"><i class="fas fa-filter"></i> Aplicar Filtros</button>
        </div>
    </form>

    <table>
        <thead>
            <tr>
                <th onclick="sortTable(0)">ID</th>
                <th onclick="sortTable(1)">Nome do Afiliado</th>
                <th onclick="sortTable(2)">Valor Total Depositado</th>
                <th onclick="sortTable(3)">Total de Cadastros</th>
                <th onclick="sortTable(4)">Total de Depositantes</th>
            </tr>
        </thead>
        <tbody>
            <?php
            if ($result && $result->num_rows > 0) {
                while ($row = $result->fetch_assoc()) {
                    echo "<tr>";
                    echo "<td>{$row['inviter']}</td>";
                    echo "<td>{$row['inviter_name']}</td>";
                    echo "<td>R$ " . number_format($row['total_deposited_amount'], 2, ',', '.') . "</td>";
                    echo "<td>{$row['total_registrations']}</td>";
                    echo "<td>{$row['total_status_1']}</td>";
                    echo "</tr>";
                }
            } else {
                echo "<tr><td colspan='5'>Nenhum registro encontrado.</td></tr>";
            }
            ?>
        </tbody>
    </table>

    <script>
    function sortTable(colIndex) {
        var table = document.querySelector('table');
        var rows = Array.from(table.querySelectorAll('tbody tr'));
        var sortOrder = table.rows[0].cells[colIndex].getAttribute('data-order') || 'asc';

        rows.sort(function(rowA, rowB) {
            var cellA = rowA.cells[colIndex].textContent.trim();
            var cellB = rowB.cells[colIndex].textContent.trim();

            if (colIndex >= 2 && colIndex <= 4) {
                cellA = parseCurrencyValue(cellA);
                cellB = parseCurrencyValue(cellB);
            }

            if (sortOrder === 'asc') {
                return compareValues(cellA, cellB);
            } else {
                return compareValues(cellB, cellA);
            }
        });

        rows.forEach(function(row) {
            table.querySelector('tbody').appendChild(row);
        });

        table.rows[0].cells[colIndex].setAttribute('data-order', sortOrder === 'asc' ? 'desc' : 'asc');
    }

    function parseCurrencyValue(value) {
        var numericValue = value.replace(/[^\d,.-]/g, '').replace(',', '.');
        return parseFloat(numericValue);
    }

    function compareValues(valueA, valueB) {
        return valueA - valueB;
    }
    </script>

</body>
</html>
