/**
 * ================================================================================
 * GOOGLE APPS SCRIPT - Backend untuk SPP Tapak Suci Galunggung
 * ================================================================================
 * PENTING: Salin semua kode ini ke project Google Apps Script yang sudah ada
 * (atau buat baru), lalu Deploy as Web App (Access: Anyone, Execute as: Me).
 * Copy URL Web App ke file google-sheets-client.php (konstanta WEB_APP_URL).
 * 
 * Sheet yang dibutuhkan di Google Spreadsheet:
 * 1. Master_siswa   -> Kolom: ID, Nama, Status, Tanggal_Daftar
 * 2. Transaksi_luran -> Kolom: ID_Siswa, Bulan, Tahun, Nominal, Waktu, Metode, Bukti_URL
 * 3. Verifikasi_bukti -> Kolom: ID_Verifikasi, ID_Siswa, Nama_Siswa, Bulan, Tahun,
 *                       Nominal, Metode, File_Bukti_URL, Status, Waktu_Request,
 *                       Waktu_Proses, Admin_Proses
 * ================================================================================
 */

var TIMEZONE = "Asia/Jakarta";
var SPREADSHEET_ID = PropertiesService.getScriptProperties().getProperty('SPREADSHEET_ID') || '';
var FOLDER_ID_DRIVE = PropertiesService.getScriptProperties().getProperty('FOLDER_ID_DRIVE') || '';

/**
 * Entry point untuk HTTP GET (baca sheet).
 * OPTIMASI: Hanya ambil baris yang benar-benar ada datanya agar tidak lambat.
 */
function doGet(e) {
  try {
    var sheetName = e.parameter.sheet;
    if (!sheetName) {
      return createJsonResponse({error: "Parameter sheet diperlukan"});
    }

    var ss = SpreadsheetApp.openById(SPREADSHEET_ID);
    var sheet = ss.getSheetByName(sheetName);

    if (!sheet) {
      return createJsonResponse({error: "Sheet '" + sheetName + "' tidak ditemukan"});
    }

    var lastRow = sheet.getLastRow();
    var lastCol = sheet.getLastColumn();
    
    // Jika sheet kosong (hanya ada header atau benar-benar kosong)
    if (lastRow === 0) {
      return createJsonResponse({values: []});
    }

    // ✅ OPTIMASI: Hanya ambil range yang ada datanya (tidak membaca ribuan baris kosong di bawah)
    var data = sheet.getRange(1, 1, lastRow, lastCol).getValues();
    return createJsonResponse({values: data});
    
  } catch (err) {
    return createJsonResponse({error: err.toString()});
  }
}

/**
 * Entry point untuk HTTP POST (tulis sheet & upload file Drive).
 * Mendukung baik application/json (legacy) maupun multipart/form-data (upload Drive).
 */
function doPost(e) {
  var lock = LockService.getScriptLock();
  try {
    lock.waitLock(30000);
  } catch (err) {
    return createJsonResponse({error: "Server sibuk, coba lagi nanti"});
  }

  try {
    var contentType = e.contentType || '';

    // ============================================================================
    // JIKA MULTIPART/FORM-DATA -> Upload file ke Google Drive
    // ============================================================================
    if (contentType.indexOf('multipart/form-data') !== -1) {
      return handleUploadDrive(e);
    }

    // ============================================================================
    // JIKA JSON -> Operasi sheet (append/update/delete)
    // ============================================================================
    var params = JSON.parse(e.postData.contents);
    var sheetName = params.sheet;
    var action = params.action || 'append';
    var ss = SpreadsheetApp.openById(SPREADSHEET_ID);
    var sheet = ss.getSheetByName(sheetName);

    if (!sheet) {
      return createJsonResponse({error: "Sheet '" + sheetName + "' tidak ditemukan"});
    }

    // 1. Jika Action APPEND, langsung jalankan tanpa membaca seluruh isi sheet
    if (action === 'append') {
      sheet.appendRow(params.values);
      return createJsonResponse({success: true, action: "append"});
    }

    // 2. Baca data kolom pertama saja (ID) jika butuh pencarian update/delete
    var keyId = params.keyId ? params.keyId.toString().trim() : null;
    if (!keyId) return createJsonResponse({error: "keyId wajib diisi untuk " + action});

    var lastRow = sheet.getLastRow();
    if (lastRow <= 1) return createJsonResponse({error: "Data ID #" + keyId + " tidak ditemukan"});

    // Hanya ambil kolom pertama (ID) untuk efisiensi memori
    var idColumn = sheet.getRange(1, 1, lastRow, 1).getValues();

    if (action === 'update') {
      for (var i = 1; i < idColumn.length; i++) {
        if (idColumn[i][0] && idColumn[i][0].toString().trim() === keyId) {
          var rowNum = i + 1;
          var lastColumn = sheet.getLastColumn();
          if (!Array.isArray(params.values) || lastColumn < 1) {
            return createJsonResponse({error: "Data update tidak valid"});
          }
          var updatedRow = params.values.slice(0, lastColumn);
          while (updatedRow.length < lastColumn) updatedRow.push('');
          sheet.getRange(rowNum, 1, 1, lastColumn).setValues([updatedRow]);
          SpreadsheetApp.flush();
          return createJsonResponse({success: true, action: "update"});
        }
      }
      return createJsonResponse({error: "Data ID #" + keyId + " tidak ditemukan"});
    }

    if (action === 'delete') {
      for (var i = 1; i < idColumn.length; i++) {
        if (idColumn[i][0] && idColumn[i][0].toString().trim() === keyId) {
          sheet.deleteRow(i + 1);
          return createJsonResponse({success: true, action: "delete"});
        }
      }
      return createJsonResponse({error: "Data ID #" + keyId + " tidak ditemukan"});
    }

    return createJsonResponse({error: "Aksi tidak dikenali: " + action});

  } catch (error) {
    return createJsonResponse({error: error.toString()});
  } finally {
    lock.releaseLock();
  }
}

/**
 * ================================================================================
 * FUNGSI: Upload file bukti transfer ke Google Drive
 * Dipanggil ketika contentType adalah multipart/form-data
 * ================================================================================
 */
function handleUploadDrive(e) {
  try {
    var action = e.parameter.action;
    if (action !== 'upload_drive') {
      return createJsonResponse({success: false, error: 'Aksi upload tidak valid'});
    }

    var fileName = e.parameter.file_name || 'uploaded_file';
    var fileBlob = e.parameter.file; // Apps Script menyediakan file sebagai blob untuk multipart

    if (!fileBlob) {
      return createJsonResponse({success: false, error: 'File tidak ditemukan dalam request'});
    }

    // Tentukan folder tujuan di Google Drive
    var folder;
    if (FOLDER_ID_DRIVE) {
      folder = DriveApp.getFolderById(FOLDER_ID_DRIVE);
    } else {
      folder = DriveApp.getRootFolder();
    }

    // Simpan file ke Drive
    var file = folder.createFile(fileBlob);
    file.setName(fileName);

    // Opsional: set sharing agar bisa diakses tanpa login (view only)
    try {
      file.setSharing(DriveApp.Access.ANYONE_WITH_LINK, DriveApp.Permission.VIEW);
    } catch (sharingErr) {
      // Abaikan jika tidak bisa set sharing
    }

    var fileId = file.getId();
    
    // ✅ OPTIMASI: Gunakan direct link thumbnail agar gambar langsung tampil di web (bukan halaman login Google)
    var fileUrl = 'https://drive.google.com/thumbnail?id=' + fileId + '&sz=w1000'; 

    return createJsonResponse({
      success: true,
      fileId: fileId,
      fileUrl: fileUrl,
      fileName: fileName
    });

  } catch (err) {
    return createJsonResponse({success: false, error: err.toString()});
  }
}

/**
 * Helper untuk membuat respons JSON.
 */
function createJsonResponse(obj) {
  return ContentService.createTextOutput(JSON.stringify(obj))
    .setMimeType(ContentService.MimeType.JSON);
}