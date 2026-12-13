<?php
$host = "localhost";
$user = "root";
$pass = "";
$dbname = "lost_and_found";

$conn = new mysqli($host, $user, $pass, $dbname);
if ($conn->connect_error) {
    die(json_encode(["ok" => false, "error" => "DB connection failed"]));
}
?>