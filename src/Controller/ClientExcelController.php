<?php

namespace App\Controller;

use App\Service\SpreadsheetExport;
use App\Repository\ClientRepository;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

class ClientExcelController extends AbstractController
{
    #[Route('/api/clients/export/excel', name: 'clients_export_excel', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function exportToExcel(ClientRepository $clientRepository): StreamedResponse
    {
        SpreadsheetExport::raiseMemoryLimit('256M');

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Clients');

        $headers = [
            'ID', 'Name', 'Code', 'Email', 'Phone', 'Address',
            'VAT Number', 'Account Type', 'Active', 'Archived',
            'Users Count', 'Created At'
        ];
        $this->writeHeaders($sheet, $headers);

        $clients = $clientRepository->createQueryBuilder('c')
            ->leftJoin('c.users', 'u')
            ->select('c', 'u')
            ->orderBy('c.name', 'ASC')
            ->getQuery()
            ->getResult();

        $row = 2;
        foreach ($clients as $client) {
            $sheet->setCellValue('A' . $row, $client->getId());
            SpreadsheetExport::text($sheet, 'B' . $row, $client->getName());
            SpreadsheetExport::text($sheet, 'C' . $row, $client->getCode());
            SpreadsheetExport::text($sheet, 'D' . $row, $client->getEmail());
            SpreadsheetExport::text($sheet, 'E' . $row, $client->getPhoneNumber());
            SpreadsheetExport::text($sheet, 'F' . $row, $client->getAddress());
            SpreadsheetExport::text($sheet, 'G' . $row, $client->getVatNumber());
            $sheet->setCellValue('H' . $row, $client->getIsClientAgent() ? 'Agent' : 'Customer');
            $sheet->setCellValue('I' . $row, $client->getIsActive() ? 'Yes' : 'No');
            $sheet->setCellValue('J' . $row, $client->getIsArchived() ? 'Yes' : 'No');
            $sheet->setCellValue('K' . $row, $client->getUsers()->count());
            $sheet->setCellValue('L' . $row, $client->getCreatedAt()?->format('Y-m-d H:i:s') ?? '');

            if ($row % 2 == 0) {
                $sheet->getStyle('A' . $row . ':L' . $row)->applyFromArray([
                    'fill' => [
                        'fillType' => Fill::FILL_SOLID,
                        'startColor' => ['rgb' => 'F2F2F2']
                    ]
                ]);
            }

            $row++;
        }

        $sheet->setAutoFilter('A1:L' . ($row - 1));

        $writer = new Xlsx($spreadsheet);
        $response = new StreamedResponse(function () use ($writer) {
            $writer->save('php://output');
        });

        $filename = 'clients_' . date('Y-m-d_H-i-s') . '.xlsx';
        $response->headers->set('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $response->headers->set('Content-Disposition', 'attachment; filename="' . $filename . '"');
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    private function writeHeaders($sheet, array $headers): void
    {
        $headerStyle = [
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '4472C4']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => '000000']]]
        ];

        $column = 'A';
        foreach ($headers as $header) {
            $sheet->setCellValue($column . '1', $header);
            $sheet->getStyle($column . '1')->applyFromArray($headerStyle);
            $sheet->getColumnDimension($column)->setAutoSize(true);
            $column++;
        }
    }
}
