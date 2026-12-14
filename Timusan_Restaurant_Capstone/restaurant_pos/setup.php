<?php
require_once __DIR__.'/includes/db.php'; require_once __DIR__.'/includes/auth.php'; require_roles(['admin']);
require_once __DIR__.'/includes/recipe_ocr.php';
require_once __DIR__.'/includes/kitchen_ops.php';
ensure_kitchen_ops_schema($pdo);
$msg=''; $msgType='success'; $ingredientRows=[['name'=>'','unit'=>'','stock'=>'','reorder'=>'']]; $recipeRows=[['ingredient_id'=>'','quantity'=>'']]; $selectedRecipeProduct=''; $productName=''; $productPrice=''; $selectedProductCategory=''; $newUserFullName=''; $newUserUsername=''; $newUserRole='waiter'; $recipeOcrText=''; $recipeOcrReview=[];
$manualRecipeProductId=''; $manualRecipeRows=[['ingredient_id'=>'','quantity'=>'']]; $manualRecipeSubmitted=false;
$setupSectionInput=$_SERVER['REQUEST_METHOD']==='POST'?($_POST['section']??'products'):($_GET['section']??'products');
$setupSections=['products','ingredients','recipes','team','catalog','stock','audit'];
$activeSetupSection=is_scalar($setupSectionInput) && in_array((string)$setupSectionInput,$setupSections,true)?(string)$setupSectionInput:'products';
if($_SERVER['REQUEST_METHOD']==='POST' && empty($_POST) && (int)($_SERVER['CONTENT_LENGTH']??0)>0){
  $msg='The upload was too large. Use an image under 8 MB.'; $msgType='danger';
} elseif($_SERVER['REQUEST_METHOD']==='POST'){
  verify_csrf_or_fail();
  $type=$_POST['type']??'';
  if($type==='product'){
    $productName=is_scalar($_POST['name']??null)?trim((string)$_POST['name']):'';
    $productPrice=is_scalar($_POST['price']??null)?trim((string)$_POST['price']):'';
    $selectedProductCategory=is_scalar($_POST['category_id']??null)?(string)$_POST['category_id']:'';
    $categoryId=filter_var($selectedProductCategory,FILTER_VALIDATE_INT);
    if(preg_match('/\A.{1,120}\z/us',$productName)!==1 || !is_numeric($productPrice) || (float)$productPrice<0 || (float)$productPrice>99999999.99 || $categoryId===false || $categoryId<1){
      $msg='Enter a product name, a valid price, and select a category.'; $msgType='danger';
    } else {
      $categoryCheck=$pdo->prepare("SELECT id FROM categories WHERE id=?");
      $categoryCheck->execute([$categoryId]);
      if(!$categoryCheck->fetchColumn()){
        $msg='The selected category could not be found.'; $msgType='danger';
      } else {
        $s=$pdo->prepare("INSERT INTO products(category_id,name,price) VALUES(?,?,?)");
        $s->execute([$categoryId,$productName,(float)$productPrice]);
        log_audit($pdo,'product_added',$productName.' · ₱'.number_format((float)$productPrice,2));
        $msg='Product added.';
        $productName=''; $productPrice=''; $selectedProductCategory='';
      }
    }
  } elseif($type==='product_update'){
    $id=filter_var($_POST['product_id']??null,FILTER_VALIDATE_INT);
    $name=is_scalar($_POST['name']??null)?trim((string)$_POST['name']):'';
    $price=is_scalar($_POST['price']??null)?trim((string)$_POST['price']):'';
    $categoryId=filter_var($_POST['category_id']??null,FILTER_VALIDATE_INT);
    $isAvailable=isset($_POST['is_available'])?1:0;
    if($id===false || $id<1 || preg_match('/\A.{1,120}\z/us',$name)!==1 || !is_numeric($price) || (float)$price<0 || (float)$price>99999999.99 || $categoryId===false || $categoryId<1){
      $msg='Enter a valid product name, non-negative price, and category.'; $msgType='danger';
    } else {
      $categoryCheck=$pdo->prepare("SELECT id FROM categories WHERE id=?");
      $categoryCheck->execute([$categoryId]);
      $productExists=$pdo->prepare("SELECT id FROM products WHERE id=?");
      $productExists->execute([$id]);
      if(!$categoryCheck->fetchColumn()){
        $msg='The selected category could not be found.'; $msgType='danger';
      } elseif(!$productExists->fetchColumn()){
        $msg='The product could not be found.'; $msgType='danger';
      } else {
        $pdo->prepare("UPDATE products SET category_id=?,name=?,price=?,is_available=? WHERE id=?")->execute([$categoryId,$name,(float)$price,$isAvailable,$id]);
        log_audit($pdo,'product_updated',$name.' · ₱'.number_format((float)$price,2).' · '.($isAvailable?'Available':'Sold out'));
        $msg='Product updated.';
      }
    }
  } elseif($type==='ingredient'){
    $names=$_POST['ingredient_names']??null;
    $units=$_POST['ingredient_units']??null;
    $stocks=$_POST['ingredient_stocks']??null;
    $reorders=$_POST['ingredient_reorders']??null;
    $ingredientError='';
    if(!is_array($names) || !is_array($units) || !is_array($stocks) || !is_array($reorders)){
      $ingredientError='Add at least one complete ingredient row.';
    } else {
      $names=array_values($names); $units=array_values($units); $stocks=array_values($stocks); $reorders=array_values($reorders);
      $rowCount=max(count($names),count($units),count($stocks),count($reorders));
      $ingredientRows=[];
      for($index=0;$index<$rowCount;$index++){
        $name=$names[$index]??''; $unit=$units[$index]??''; $stock=$stocks[$index]??''; $reorder=$reorders[$index]??'';
        $ingredientRows[]=[
          'name'=>is_scalar($name)?trim((string)$name):'',
          'unit'=>is_scalar($unit)?trim((string)$unit):'',
          'stock'=>is_scalar($stock)?trim((string)$stock):'',
          'reorder'=>is_scalar($reorder)?trim((string)$reorder):''
        ];
      }
      if(!$ingredientRows){ $ingredientRows=[['name'=>'','unit'=>'','stock'=>'','reorder'=>'']]; }
      if($rowCount===0 || count($names)!==$rowCount || count($units)!==$rowCount || count($stocks)!==$rowCount || count($reorders)!==$rowCount){
        $ingredientError='Complete every ingredient row before saving.';
      } else {
        foreach($ingredientRows as $row){
          if(preg_match('/\A.{1,120}\z/us',$row['name'])!==1 || preg_match('/\A.{1,20}\z/us',$row['unit'])!==1 ||
             !preg_match('/\A\d+(?:\.\d{1,3})?\z/',$row['stock']) || !preg_match('/\A\d+(?:\.\d{1,3})?\z/',$row['reorder']) ||
             (float)$row['stock']>999999999.999 || (float)$row['reorder']>999999999.999){
            $ingredientError='Enter a name, unit, and non-negative stock and reorder level (up to 3 decimal places) for every row.';
            break;
          }
        }
      }
      if($ingredientError===''){
        try{
          $pdo->beginTransaction();
          $exists=$pdo->prepare("SELECT id FROM ingredients WHERE name=?");
          $insert=$pdo->prepare("INSERT INTO ingredients(name,unit,current_stock,reorder_level) VALUES(?,?,?,?)");
          $duplicateName=null;
          foreach($ingredientRows as $row){
            $exists->execute([$row['name']]);
            if($exists->fetchColumn()){ $duplicateName=$row['name']; break; }
            $insert->execute([$row['name'],$row['unit'],(float)$row['stock'],(float)$row['reorder']]);
          }
          if($duplicateName!==null){
            $pdo->rollBack();
            $ingredientError='Ingredient "'.$duplicateName.'" already exists. No rows were saved.';
          } else {
            $pdo->commit();
            log_audit($pdo,'ingredients_added',count($ingredientRows).' ingredient(s) added');
            $msg='Saved '.count($ingredientRows).' ingredients.';
            $ingredientRows=[['name'=>'','unit'=>'','stock'=>'','reorder'=>'']];
          }
        } catch(PDOException $e){
          if($pdo->inTransaction()){ $pdo->rollBack(); }
          if(isset($e->errorInfo[1]) && (int)$e->errorInfo[1]===1062){
            $ingredientError='An ingredient with that name already exists. No rows were saved.';
          } else {
            throw $e;
          }
        }
      }
    }
    if($ingredientError!==''){ $msg=$ingredientError; $msgType='danger'; }
  } elseif($type==='ingredient_update'){
    $id=filter_var($_POST['ingredient_id']??null,FILTER_VALIDATE_INT);
    $name=trim((string)($_POST['name']??''));
    $unit=trim((string)($_POST['unit']??''));
    $reorder=$_POST['reorder']??'';
    if($id===false || $id<1 || $name==='' || $unit==='' || !is_numeric($reorder) || (float)$reorder<0){
      $msg='Enter a valid ingredient name, unit, and non-negative reorder level.'; $msgType='danger';
    } else {
      $duplicate=$pdo->prepare("SELECT id FROM ingredients WHERE name=? AND id<>?");
      $duplicate->execute([$name,$id]);
      if($duplicate->fetchColumn()){
        $msg='Another ingredient already uses that name.'; $msgType='danger';
      } else {
        $exists=$pdo->prepare("SELECT id FROM ingredients WHERE id=?");
        $exists->execute([$id]);
        if(!$exists->fetchColumn()){
          $msg='The ingredient could not be found.'; $msgType='danger';
        } else {
          $update=$pdo->prepare("UPDATE ingredients SET name=?,unit=?,reorder_level=? WHERE id=?");
          $update->execute([$name,$unit,(float)$reorder,$id]);
          log_audit($pdo,'ingredient_updated',$name.' ('.$unit.', reorder '.(float)$reorder.')');
          $msg='Ingredient details updated.';
        }
      }
    }
  } elseif($type==='recipe_ocr'){
    $selectedRecipeProduct=is_scalar($_POST['product_id']??null)?(string)$_POST['product_id']:'';
    $productId=filter_var($selectedRecipeProduct,FILTER_VALIDATE_INT);
    $recipeRows=[];
    $ocrError='';
    if($productId===false || $productId<1){
      $ocrError='Select a valid product before reading an image.';
    } else {
      $productCheck=$pdo->prepare("SELECT id FROM products WHERE id=?");
      $productCheck->execute([$productId]);
      if(!$productCheck->fetchColumn()){ $ocrError='The selected product could not be found.'; }
    }
    $image=$_FILES['recipe_image']??null;
    if($ocrError==='' && (!is_array($image) || !isset($image['error']) || $image['error']!==UPLOAD_ERR_OK)){
      $ocrError='Choose an image to upload. The image may be too large or the upload may have failed.';
    }
    if($ocrError==='' && (!isset($image['size']) || $image['size']<1 || $image['size']>8388608)){
      $ocrError='Choose an image smaller than 8 MB.';
    }
    if($ocrError==='' && (!isset($image['tmp_name']) || !is_uploaded_file($image['tmp_name']))){
      $ocrError='The uploaded image could not be verified.';
    }
    if($ocrError===''){
      $imageInfo=@getimagesize($image['tmp_name']);
      $fileInfo=new finfo(FILEINFO_MIME_TYPE);
      $mime=$fileInfo->file($image['tmp_name']);
      $allowedMimes=['image/jpeg','image/png','image/webp'];
      if($imageInfo===false || !in_array($mime,$allowedMimes,true) || $mime!==($imageInfo['mime']??'')){
        $ocrError='Upload a valid JPG, PNG, or WebP recipe image.';
      } elseif(($imageInfo[0]??0)<1 || ($imageInfo[1]??0)<1 || $imageInfo[0]*$imageInfo[1]>20000000){
        $ocrError='The image dimensions are too large. Use an image under 20 megapixels.';
      }
    }
    if($ocrError===''){
      if(!function_exists('exec')){ $ocrError='PHP exec() is disabled. Enable it in the XAMPP PHP configuration and restart Apache.'; }
      $tesseract=recipe_ocr_find_tesseract();
      if($ocrError==='' && $tesseract===null){
        $ocrError='Tesseract OCR was not found. Restart Apache after installing it, or set the TESSERACT_PATH environment variable.';
      } elseif($ocrError===''){
        $preparedImagePath='';
        $ocrResult='';
        $ocrStatus=0;
        try{
          $preparedImagePath=recipe_ocr_preprocess_image($image['tmp_name']);
          $command=escapeshellarg($tesseract).' '.escapeshellarg($preparedImagePath).' stdout -l eng --psm 6 2>&1';
          exec($command,$ocrOutput,$ocrStatus);
          $ocrResult=trim(implode("\n",$ocrOutput));
        } catch(RuntimeException $error){
          $ocrError=$error->getMessage();
        } finally{
          if($preparedImagePath!=='' && is_file($preparedImagePath)){ @unlink($preparedImagePath); }
        }
        if($ocrError==='' && $ocrStatus!==0){
          $ocrError='Tesseract could not read the image (exit code '.$ocrStatus.'). Check the OCR installation and try a clear recipe-list image.';
        } elseif($ocrError==='' && $ocrResult===''){
          $ocrError='No text was found. Try a clearer, well-lit photo of a printed ingredient list.';
        } elseif($ocrError===''){
          $recipeOcrText=$ocrResult;
          $ingredientLookup=[];
          $availableIngredients=$pdo->query("SELECT id,name,unit FROM ingredients ORDER BY name")->fetchAll();
          foreach($availableIngredients as $ingredient){
            $ingredientLookup[recipe_ocr_normalize_name($ingredient['name'])][]=$ingredient;
          }
          $matchedRows=[];
          foreach(preg_split('/\R/u',$recipeOcrText) as $ocrLine){
            if(trim($ocrLine)==='' || recipe_ocr_is_table_header($ocrLine) || recipe_ocr_is_section_heading($ocrLine)){ continue; }
            $parsed=recipe_ocr_parse_line($ocrLine);
            $matches=$parsed===null?[]:($ingredientLookup[recipe_ocr_normalize_name($parsed['name'])]??[]);
            if($parsed!==null && count($matches)<=1 && (!$matches || recipe_ocr_normalize_unit($matches[0]['unit'])===$parsed['unit'])){
              $ingredientId=$matches?(string)$matches[0]['id']:'';
              $key=$ingredientId!==''?'existing:'.$ingredientId:'new:'.recipe_ocr_normalize_name($parsed['name']);
              if(isset($matchedRows[$key])){
                if($matchedRows[$key]['unit']!==$parsed['unit']){
                  $recipeOcrReview[]=['line'=>$ocrLine,'reason'=>'The same ingredient was read with different units.'];
                  continue;
                }
                $combinedQuantity=(float)$matchedRows[$key]['quantity']+$parsed['quantity'];
                if($combinedQuantity>99999999.9999){
                  $recipeOcrReview[]=['line'=>$ocrLine,'reason'=>'Combined quantity exceeds the recipe field limit.'];
                  continue;
                }
                $matchedRows[$key]['quantity']=(string)$combinedQuantity;
              } else {
                $matchedRows[$key]=[
                  'ingredient_id'=>$ingredientId,
                  'name'=>$matches?$matches[0]['name']:$parsed['name'],
                  'unit'=>$matches?$matches[0]['unit']:$parsed['unit'],
                  'quantity'=>(string)$parsed['quantity']
                ];
              }
            } else {
              $reason=$parsed===null?'Could not read ingredient, quantity, and unit.':(count($matches)>1?'More than one inventory item has this name.':'The ingredient unit does not match its inventory record.');
              $recipeOcrReview[]=['line'=>$ocrLine,'reason'=>$reason];
            }
          }
          $recipeRows=array_values($matchedRows);
          if(!$recipeRows){ $recipeRows=[['ingredient_id'=>'','name'=>'','unit'=>'','quantity'=>'']]; }
          $msg='Image read. Review the recognized ingredients and quantities before confirming.';
          if($recipeOcrReview){ $msgType='warning'; }
        }
      }
    }
    if($ocrError!==''){ $msg=$ocrError; $msgType='danger'; }
    if(!$recipeRows){ $recipeRows=[['ingredient_id'=>'','quantity'=>'']]; }
  } elseif($type==='recipe'){
    $selectedRecipeProduct=is_scalar($_POST['product_id']??null)?(string)$_POST['product_id']:'';
    $productId=filter_var($selectedRecipeProduct,FILTER_VALIDATE_INT);
    $ingredientIds=$_POST['ingredient_ids']??null;
    $ingredientNames=$_POST['ingredient_names']??null;
    $ingredientUnits=$_POST['ingredient_units']??null;
    $quantities=$_POST['quantities']??null;
    $recipeError='';
    if($productId===false || $productId<1){
      $recipeError='Select a valid product.';
    } elseif(!is_array($ingredientIds) || !is_array($ingredientNames) || !is_array($ingredientUnits) || !is_array($quantities)){
      $recipeError='Add at least one ingredient and its quantity.';
    } else {
      $ingredientIds=array_values($ingredientIds);
      $ingredientNames=array_values($ingredientNames);
      $ingredientUnits=array_values($ingredientUnits);
      $quantities=array_values($quantities);
      $rowCount=max(count($ingredientIds),count($ingredientNames),count($ingredientUnits),count($quantities));
      $recipeRows=[];
      for($index=0;$index<$rowCount;$index++){
        $ingredientId=$ingredientIds[$index]??'';
        $ingredientName=$ingredientNames[$index]??'';
        $ingredientUnit=$ingredientUnits[$index]??'';
        $quantity=$quantities[$index]??'';
        $recipeRows[]=[
          'ingredient_id'=>is_scalar($ingredientId)?(string)$ingredientId:'',
          'name'=>is_scalar($ingredientName)?trim((string)$ingredientName):'',
          'unit'=>is_scalar($ingredientUnit)?trim((string)$ingredientUnit):'',
          'quantity'=>is_scalar($quantity)?(string)$quantity:''
        ];
      }
      if(!$recipeRows){ $recipeRows=[['ingredient_id'=>'','name'=>'','unit'=>'','quantity'=>'']]; }
      if($rowCount===0 || count($ingredientIds)!==$rowCount || count($ingredientNames)!==$rowCount || count($ingredientUnits)!==$rowCount || count($quantities)!==$rowCount){
        $recipeError='Add a valid ingredient and quantity for every row.';
      } else {
        $productCheck=$pdo->prepare("SELECT id FROM products WHERE id=?");
        $productCheck->execute([$productId]);
        if(!$productCheck->fetchColumn()){
          $recipeError='The selected product could not be found.';
        } else {
          try{
            $pdo->beginTransaction();
            $ingredientById=$pdo->prepare("SELECT id,name,unit FROM ingredients WHERE id=?");
            $ingredientByName=$pdo->prepare("SELECT id,name,unit FROM ingredients WHERE name=?");
            $insertIngredient=$pdo->prepare("INSERT INTO ingredients(name,unit,current_stock,reorder_level) VALUES(?,?,0,0)");
            $seenIngredients=[]; $recipeMappings=[];
            foreach($recipeRows as $row){
              $ingredientId=null;
              $quantity=trim($row['quantity']);
              if(!is_numeric($quantity) || (float)$quantity<=0 || (float)$quantity>99999999.9999 ||
                 preg_match('/\A.{1,120}\z/us',$row['name'])!==1 || preg_match('/\A.{1,20}\z/us',$row['unit'])!==1){
                $recipeError='Each ingredient needs a valid name, unit, and quantity greater than zero.';
                break;
              }
              if($row['ingredient_id']!==''){
                $ingredientId=filter_var($row['ingredient_id'],FILTER_VALIDATE_INT);
                if($ingredientId===false || $ingredientId<1){
                  $recipeError='One of the selected inventory ingredients is invalid.';
                  break;
                }
                $ingredientById->execute([$ingredientId]);
                $existingIngredient=$ingredientById->fetch();
                if(!$existingIngredient ||
                   recipe_ocr_normalize_name($existingIngredient['name'])!==recipe_ocr_normalize_name($row['name']) ||
                   recipe_ocr_normalize_unit($existingIngredient['unit'])!==recipe_ocr_normalize_unit($row['unit'])){
                  $recipeError='An inventory ingredient changed while the recipe was being confirmed. Read the image again.';
                  break;
                }
              } else {
                $ingredientByName->execute([$row['name']]);
                $existingIngredient=$ingredientByName->fetch();
                if($existingIngredient){
                  if(recipe_ocr_normalize_unit($existingIngredient['unit'])!==recipe_ocr_normalize_unit($row['unit'])){
                    $recipeError='An ingredient with the same name already exists with a different unit.';
                    break;
                  }
                  $ingredientId=(int)$existingIngredient['id'];
                } else {
                  $insertIngredient->execute([$row['name'],$row['unit']]);
                  $ingredientId=(int)$pdo->lastInsertId();
                }
              }
              if(isset($seenIngredients[$ingredientId])){
                $recipeError='Each ingredient can only be listed once per product.';
                break;
              }
              $seenIngredients[$ingredientId]=true;
              $recipeMappings[]=[$productId,$ingredientId,(float)$quantity];
            }
            if($recipeError===''){
              $saveRecipe=$pdo->prepare("INSERT INTO recipes(product_id,ingredient_id,quantity_per_serving) VALUES(?,?,?) ON DUPLICATE KEY UPDATE quantity_per_serving=VALUES(quantity_per_serving)");
              foreach($recipeMappings as $mapping){ $saveRecipe->execute($mapping); }
              $pdo->commit();
              log_audit($pdo,'recipe_saved_ocr','Product #'.$productId.' · '.count($recipeMappings).' ingredient(s)');
              $msg='Recipe ingredients saved. New inventory ingredients were added with zero stock and zero reorder level; record actual stock in Inventory.';
            } else {
              $pdo->rollBack();
            }
          } catch(Throwable $e){
            if($pdo->inTransaction()){ $pdo->rollBack(); }
            throw $e;
          }
        }
      }
    }
    if($recipeError!==''){ $msg=$recipeError; $msgType='danger'; }
  } elseif($type==='recipe_manual'){
    $manualRecipeSubmitted=true;
    $manualRecipeProductId=is_scalar($_POST['product_id']??null)?(string)$_POST['product_id']:'';
    $productId=filter_var($manualRecipeProductId,FILTER_VALIDATE_INT);
    $ingredientIds=$_POST['manual_ingredient_ids']??null;
    $quantities=$_POST['manual_quantities']??null;
    $manualError='';
    if($productId===false || $productId<1){
      $manualError='Select a valid product for the recipe.';
    } elseif(!is_array($ingredientIds) || !is_array($quantities)){
      $manualError='Add at least one ingredient and quantity.';
    } else {
      $ingredientIds=array_values($ingredientIds);
      $quantities=array_values($quantities);
      $rowCount=max(count($ingredientIds),count($quantities));
      $manualRecipeRows=[];
      for($index=0;$index<$rowCount;$index++){
        $manualRecipeRows[]=[
          'ingredient_id'=>is_scalar($ingredientIds[$index]??null)?(string)$ingredientIds[$index]:'',
          'quantity'=>is_scalar($quantities[$index]??null)?trim((string)$quantities[$index]):''
        ];
      }
      if(!$manualRecipeRows){ $manualRecipeRows=[['ingredient_id'=>'','quantity'=>'']]; }
      if($rowCount===0 || count($ingredientIds)!==$rowCount || count($quantities)!==$rowCount){
        $manualError='Complete every recipe row before saving.';
      } else {
        $productCheck=$pdo->prepare("SELECT id,name FROM products WHERE id=?");
        $productCheck->execute([$productId]);
        $targetProduct=$productCheck->fetch();
        if(!$targetProduct){
          $manualError='The selected product could not be found.';
        } else {
          $ingCheck=$pdo->prepare("SELECT id FROM ingredients WHERE id=?");
          $seen=[]; $mappings=[];
          foreach($manualRecipeRows as $row){
            $iid=filter_var($row['ingredient_id'],FILTER_VALIDATE_INT);
            $qty=$row['quantity'];
            if($iid===false || $iid<1 || !is_numeric($qty) || (float)$qty<0.0001 || (float)$qty>99999999.9999){
              $manualError='Select a valid ingredient and enter a quantity between 0.0001 and 99,999,999.9999 for every row.';
              break;
            }
            $ingCheck->execute([$iid]);
            if(!$ingCheck->fetchColumn()){
              $manualError='One of the selected ingredients could not be found.';
              break;
            }
            if(isset($seen[$iid])){
              $manualError='Each ingredient can only appear once per product recipe.';
              break;
            }
            $seen[$iid]=true;
            $mappings[]=[$productId,$iid,(float)$qty];
          }
          if($manualError===''){
            $pdo->beginTransaction();
            try{
              $pdo->prepare("DELETE FROM recipes WHERE product_id=?")->execute([$productId]);
              $ins=$pdo->prepare("INSERT INTO recipes(product_id,ingredient_id,quantity_per_serving) VALUES(?,?,?)");
              foreach($mappings as $m){ $ins->execute($m); }
              log_audit($pdo,'recipe_saved_manual',$targetProduct['name'].' (Product #'.$productId.') · '.count($mappings).' ingredient(s)');
              $pdo->commit();
              $msg='Manual recipe saved for "'.$targetProduct['name'].'".';
              $manualRecipeSubmitted=false;
            }catch(Throwable $e){
              if($pdo->inTransaction()){ $pdo->rollBack(); }
              throw $e;
            }
          }
        }
      }
    }
    if($manualError!==''){ $msg=$manualError; $msgType='danger'; }
  } elseif($type==='user'){
    $newUserFullName=is_scalar($_POST['full_name']??null)?trim((string)$_POST['full_name']):'';
    $newUserUsername=is_scalar($_POST['username']??null)?trim((string)$_POST['username']):'';
    $newUserPassword=is_string($_POST['password']??null)?$_POST['password']:'';
    $newUserRole=is_scalar($_POST['role']??null)?(string)$_POST['role']:'';
    $userError='';
    if(preg_match('/\A.{1,100}\z/us',$newUserFullName)!==1 || preg_match('/\A.{1,50}\z/us',$newUserUsername)!==1 ||
       strlen($newUserPassword)<8 || !in_array($newUserRole,['waiter','cashier','inventory','head_chef','kitchen_staff','admin'],true)){
      $userError='Enter a valid name, username, password of at least 8 characters, and role.';
    } else {
      $role=$pdo->prepare("SELECT id FROM roles WHERE role_name=?");
      $role->execute([$newUserRole]);
      $roleId=$role->fetchColumn();
      if(!$roleId){
        $userError='The selected role could not be found.';
      } else {
        $usernameCheck=$pdo->prepare("SELECT id FROM users WHERE username=?");
        $usernameCheck->execute([$newUserUsername]);
        if($usernameCheck->fetchColumn()){
          $userError='That username is already in use. Choose a different username.';
        } else {
          try{
            $createUser=$pdo->prepare("INSERT INTO users(full_name,username,password_hash,role_id) VALUES(?,?,?,?)");
            $createUser->execute([$newUserFullName,$newUserUsername,password_hash($newUserPassword,PASSWORD_DEFAULT),$roleId]);
            log_audit($pdo,'user_created',$newUserUsername.' ('.$newUserRole.')');
            $msg='User account "'.$newUserUsername.'" was saved.';
            $newUserFullName=''; $newUserUsername=''; $newUserRole='waiter';
          } catch(PDOException $e){
            if(isset($e->errorInfo[1]) && (int)$e->errorInfo[1]===1062){
              $userError='That username is already in use. Choose a different username.';
            } else {
              throw $e;
            }
          }
        }
      }
    }
    if($userError!==''){ $msg=$userError; $msgType='danger'; }
  } elseif($type==='user_update'){
    $targetId=filter_var($_POST['user_id']??null,FILTER_VALIDATE_INT);
    $newRole=is_scalar($_POST['role']??null)?(string)$_POST['role']:'';
    $isActive=isset($_POST['is_active'])?1:0;
    $newPassword=is_string($_POST['new_password']??null)?$_POST['new_password']:'';
    if($targetId===false || $targetId<1 || !in_array($newRole,['waiter','cashier','inventory','head_chef','kitchen_staff','admin'],true)){
      $msg='Select a valid user and role.'; $msgType='danger';
    } elseif($newPassword!=='' && strlen($newPassword)<8){
      $msg='Optional new password must be at least 8 characters.'; $msgType='danger';
    } else {
      $uQuery=$pdo->prepare("SELECT u.id,u.username,u.is_active,r.role_name FROM users u JOIN roles r ON r.id=u.role_id WHERE u.id=?");
      $uQuery->execute([$targetId]);
      $targetUser=$uQuery->fetch();
      if(!$targetUser){
        $msg='User account not found.'; $msgType='danger';
      } elseif((int)$targetId===(int)$_SESSION['user']['id'] && ($isActive===0 || $newRole!==$targetUser['role_name'])){
        $msg='You cannot deactivate your own account or change your own role.'; $msgType='danger';
      } else {
        $wouldLeaveNoAdmin=false;
        if($targetUser['role_name']==='admin' && ($newRole!=='admin' || $isActive===0)){
          $otherAdmins=$pdo->prepare("SELECT COUNT(*) FROM users u JOIN roles r ON r.id=u.role_id WHERE r.role_name='admin' AND u.is_active=1 AND u.id<>?");
          $otherAdmins->execute([$targetId]);
          if((int)$otherAdmins->fetchColumn()===0){ $wouldLeaveNoAdmin=true; }
        }
        if($wouldLeaveNoAdmin){
          $msg='At least one active administrator account must remain in the system.'; $msgType='danger';
        } else {
          $roleStmt=$pdo->prepare("SELECT id FROM roles WHERE role_name=?");
          $roleStmt->execute([$newRole]);
          $roleId=$roleStmt->fetchColumn();
          if(!$roleId){
            $msg='The selected role could not be found.'; $msgType='danger';
          } else {
            if($newPassword!==''){
              $pdo->prepare("UPDATE users SET role_id=?,is_active=?,password_hash=? WHERE id=?")->execute([$roleId,$isActive,password_hash($newPassword,PASSWORD_DEFAULT),$targetId]);
            } else {
              $pdo->prepare("UPDATE users SET role_id=?,is_active=? WHERE id=?")->execute([$roleId,$isActive,$targetId]);
            }
            $flags=$newRole.', '.($isActive?'active':'disabled').($newPassword!==''?', password reset':'');
            log_audit($pdo,'user_updated',$targetUser['username'].' ('.$flags.')');
            $msg='Updated account "'.$targetUser['username'].'".';
          }
        }
      }
    }
  } elseif($type==='own_password'){
    $currentPassword=is_string($_POST['current_password']??null)?$_POST['current_password']:'';
    $newPassword=is_string($_POST['new_password']??null)?$_POST['new_password']:'';
    $confirmPassword=is_string($_POST['confirm_password']??null)?$_POST['confirm_password']:'';
    $selfStmt=$pdo->prepare("SELECT password_hash FROM users WHERE id=?");
    $selfStmt->execute([(int)$_SESSION['user']['id']]);
    $selfHash=$selfStmt->fetchColumn();
    if(!$selfHash || !password_verify($currentPassword,(string)$selfHash)){
      $msg='Your current password is incorrect.'; $msgType='danger';
    } elseif(strlen($newPassword)<8){
      $msg='New password must be at least 8 characters.'; $msgType='danger';
    } elseif($newPassword!==$confirmPassword){
      $msg='New password and confirmation do not match.'; $msgType='danger';
    } else {
      $pdo->prepare("UPDATE users SET password_hash=? WHERE id=?")->execute([password_hash($newPassword,PASSWORD_DEFAULT),(int)$_SESSION['user']['id']]);
      log_audit($pdo,'own_password_changed','Administrator changed own password');
      $msg='Your password has been updated.';
    }
  }
}
$categories=$pdo->query("SELECT id,name FROM categories ORDER BY id")->fetchAll();
$products=$pdo->query("SELECT p.*,c.name AS category_name FROM products p LEFT JOIN categories c ON c.id=p.category_id ORDER BY p.name")->fetchAll();
$ingredients=$pdo->query("SELECT * FROM ingredients ORDER BY name")->fetchAll();
$teamUsers=$pdo->query("SELECT u.id,u.full_name,u.username,u.is_active,r.role_name FROM users u JOIN roles r ON r.id=u.role_id ORDER BY r.role_name,u.full_name")->fetchAll();
$ingredientsById=[];
foreach($ingredients as $ingredient){ $ingredientsById[(string)$ingredient['id']]=$ingredient; }
$editProduct=null;
if(isset($_GET['edit_product'])){
  $editPid=filter_var($_GET['edit_product'],FILTER_VALIDATE_INT);
  if($editPid===false || $editPid<1){
    $msg='Invalid product selection.'; $msgType='danger';
  } else {
    $epQuery=$pdo->prepare("SELECT id,category_id,name,price,is_available FROM products WHERE id=?");
    $epQuery->execute([$editPid]);
    $editProduct=$epQuery->fetch();
    if(!$editProduct){ $msg='The product could not be found.'; $msgType='danger'; }
    elseif($_SERVER['REQUEST_METHOD']==='POST' && ($_POST['type']??'')==='product_update'){
      $editProduct['name']=trim((string)($_POST['name']??$editProduct['name']));
      $editProduct['price']=$_POST['price']??$editProduct['price'];
      $editProduct['category_id']=$_POST['category_id']??$editProduct['category_id'];
      $editProduct['is_available']=isset($_POST['is_available'])?1:0;
    }
  }
}
if(!$manualRecipeSubmitted && isset($_GET['recipe_product'])){
  $rpId=filter_var($_GET['recipe_product'],FILTER_VALIDATE_INT);
  if($rpId!==false && $rpId>0){ $manualRecipeProductId=(string)$rpId; }
}
if(!$manualRecipeSubmitted && $manualRecipeProductId!==''){
  $mrQuery=$pdo->prepare("SELECT ingredient_id,quantity_per_serving AS quantity FROM recipes WHERE product_id=? ORDER BY id");
  $mrQuery->execute([(int)$manualRecipeProductId]);
  $loadedRows=$mrQuery->fetchAll();
  if($loadedRows){
    $manualRecipeRows=[];
    foreach($loadedRows as $lr){ $manualRecipeRows[]=['ingredient_id'=>(string)$lr['ingredient_id'],'quantity'=>(string)$lr['quantity']]; }
  }
}
$savedRecipesByProduct=[];
if($activeSetupSection==='recipes'){
  $rRows=$pdo->query("SELECT p.id,p.name,p.is_available,r.quantity_per_serving,i.name AS ingredient_name,i.unit FROM products p LEFT JOIN recipes r ON r.product_id=p.id LEFT JOIN ingredients i ON i.id=r.ingredient_id ORDER BY p.name,i.name")->fetchAll();
  foreach($rRows as $rr){
    $pid=(int)$rr['id'];
    if(!isset($savedRecipesByProduct[$pid])){
      $savedRecipesByProduct[$pid]=['id'=>$pid,'name'=>$rr['name'],'is_available'=>(int)$rr['is_available'],'items'=>[]];
    }
    if($rr['ingredient_name']!==null){
      $savedRecipesByProduct[$pid]['items'][]=['name'=>$rr['ingredient_name'],'unit'=>$rr['unit'],'qty'=>$rr['quantity_per_serving']];
    }
  }
}
$auditSearch='';
$auditLogs=[];
if($activeSetupSection==='audit'){
  $auditSearch=is_scalar($_GET['q']??null)?trim((string)$_GET['q']):'';
  if($auditSearch!==''){
    $like='%'.$auditSearch.'%';
    $aq=$pdo->prepare("SELECT a.created_at,a.action,a.details,u.full_name,u.username FROM audit_logs a LEFT JOIN users u ON u.id=a.user_id WHERE a.action LIKE ? OR a.details LIKE ? ORDER BY a.id DESC LIMIT 200");
    $aq->execute([$like,$like]);
    $auditLogs=$aq->fetchAll();
  } else {
    $auditLogs=$pdo->query("SELECT a.created_at,a.action,a.details,u.full_name,u.username FROM audit_logs a LEFT JOIN users u ON u.id=a.user_id ORDER BY a.id DESC LIMIT 200")->fetchAll();
  }
}
$editIngredient=null;
if(isset($_GET['edit_ingredient'])){
  $editId=filter_var($_GET['edit_ingredient'],FILTER_VALIDATE_INT);
  if($editId===false || $editId<1){
    $msg='Invalid ingredient selection.'; $msgType='danger';
  } else {
    $editQuery=$pdo->prepare("SELECT id,name,unit,reorder_level FROM ingredients WHERE id=?");
    $editQuery->execute([$editId]);
    $editIngredient=$editQuery->fetch();
    if(!$editIngredient){ $msg='The ingredient could not be found.'; $msgType='danger'; }
    elseif($_SERVER['REQUEST_METHOD']==='POST' && ($_POST['type']??'')==='ingredient_update'){
      $editIngredient['name']=trim((string)($_POST['name']??$editIngredient['name']));
      $editIngredient['unit']=trim((string)($_POST['unit']??$editIngredient['unit']));
      $editIngredient['reorder_level']=$_POST['reorder']??$editIngredient['reorder_level'];
    }
  }
}
require __DIR__.'/includes/header.php';
?>
<div class="setup-page">
<header class="setup-hero">
  <div class="setup-hero-top">
    <div><span class="setup-eyebrow">Restaurant operations · Control center</span><h1>System Setup</h1><p>Choose one setup area at a time. Each view contains only its matching tools.</p></div>
    <span class="setup-admin-chip">ADMIN WORKSPACE</span>
  </div>
</header>
<nav class="dashboard-tabset mt-4" aria-label="System setup sections">
  <ul class="nav nav-tabs app-dashboard-tabs">
    <li class="nav-item"><a class="nav-link <?=$activeSetupSection==='products'?'active':''?>" href="setup.php?section=products" <?=$activeSetupSection==='products'?'aria-current="page"':''?>>Menu Product</a></li>
    <li class="nav-item"><a class="nav-link <?=$activeSetupSection==='ingredients'?'active':''?>" href="setup.php?section=ingredients" <?=$activeSetupSection==='ingredients'?'aria-current="page"':''?>>Ingredients</a></li>
    <li class="nav-item"><a class="nav-link <?=$activeSetupSection==='recipes'?'active':''?>" href="setup.php?section=recipes" <?=$activeSetupSection==='recipes'?'aria-current="page"':''?>>Recipe Order</a></li>
    <li class="nav-item"><a class="nav-link <?=$activeSetupSection==='team'?'active':''?>" href="setup.php?section=team" <?=$activeSetupSection==='team'?'aria-current="page"':''?>>Team Access</a></li>
    <li class="nav-item"><a class="nav-link <?=$activeSetupSection==='catalog'?'active':''?>" href="setup.php?section=catalog" <?=$activeSetupSection==='catalog'?'aria-current="page"':''?>>Catalog</a></li>
    <li class="nav-item"><a class="nav-link <?=$activeSetupSection==='stock'?'active':''?>" href="setup.php?section=stock" <?=$activeSetupSection==='stock'?'aria-current="page"':''?>>Stock</a></li>
    <li class="nav-item"><a class="nav-link <?=$activeSetupSection==='audit'?'active':''?>" href="setup.php?section=audit" <?=$activeSetupSection==='audit'?'aria-current="page"':''?>>Audit Log</a></li>
  </ul>
</nav>
<?php if($msg):?><div class="alert alert-<?=h($msgType)?> setup-alert" role="alert"><?=h($msg)?></div><?php endif;?>

<?php if($activeSetupSection==='products'):?>
<section class="setup-section" id="products">
  <div class="setup-section-heading"><div><span class="setup-section-kicker">01 · Menu product</span><h2>Add a menu product</h2><p>Set the product name, selling price, and category.</p></div></div>
  <div class="row g-3">
    <div class="col-12">
      <article class="setup-card">
        <div class="setup-card-head"><span class="setup-card-icon" aria-hidden="true">01</span><div><h3>Add menu product</h3><p>Set the product name, price, and category.</p></div></div>
        <div class="setup-card-body">
          <form method="post"><?=csrf_field()?><input type="hidden" name="type" value="product"><input type="hidden" name="section" value="products">
            <label class="form-label" for="product-name">Product name</label><input id="product-name" class="form-control mb-3" name="name" maxlength="120" value="<?=h($productName)?>" placeholder="e.g. Beef Bulalo" required>
            <div class="row g-3"><div class="col-md-6"><label class="form-label" for="product-price">Selling price (₱)</label><input id="product-price" class="form-control" name="price" type="number" step=".01" min="0" max="99999999.99" value="<?=h($productPrice)?>" placeholder="0.00" required></div>
            <div class="col-md-6"><label class="form-label" for="product-category">Category</label><select id="product-category" class="form-select" name="category_id" required><option value="">Select category</option><?php foreach($categories as $category):?><option value="<?=$category['id']?>" <?=((string)$category['id']===$selectedProductCategory?'selected':'')?>><?=h($category['name'])?></option><?php endforeach;?></select></div></div>
            <button class="btn btn-primary mt-3">Save Product</button>
          </form>
        </div>
      </article>
    </div>
  </div>
</section>
<?php endif;?>

<?php if($activeSetupSection==='ingredients'):?>
<section class="setup-section" id="ingredients">
  <div class="setup-section-heading"><div><span class="setup-section-kicker">02 · Ingredients</span><h2>Add ingredients</h2><p>Use one form for a single ingredient or add rows to save several at once.</p></div></div>
  <div class="row g-3">
    <div class="col-12">
      <article class="setup-card">
        <div class="setup-card-head"><span class="setup-card-icon" aria-hidden="true">02</span><div><h3>Add ingredients</h3><p>Add one ingredient or enter several rows in the same form.</p></div></div>
        <div class="setup-card-body">
          <form method="post"><?=csrf_field()?><input type="hidden" name="type" value="ingredient"><input type="hidden" name="section" value="ingredients">
            <div class="row g-2 small text-muted fw-semibold d-none d-md-flex mb-2"><div class="col-md-3">Ingredient name</div><div class="col-md-2">Unit</div><div class="col-md-2">Opening stock</div><div class="col-md-2">Reorder level</div><div class="col-md-3"></div></div>
            <div id="ingredient-entry-rows"><?php foreach($ingredientRows as $row):?><div class="row g-2 align-items-start ingredient-entry-row mb-2"><div class="col-md-3"><input class="form-control" name="ingredient_names[]" maxlength="120" value="<?=h($row['name'])?>" placeholder="Ingredient name" aria-label="Ingredient name" required></div><div class="col-md-2"><input class="form-control" name="ingredient_units[]" maxlength="20" value="<?=h($row['unit'])?>" placeholder="Unit" aria-label="Unit" required></div><div class="col-md-2"><input class="form-control" name="ingredient_stocks[]" type="number" step=".001" min="0" max="999999999.999" value="<?=h($row['stock'])?>" placeholder="Opening stock" aria-label="Opening stock" required></div><div class="col-md-2"><input class="form-control" name="ingredient_reorders[]" type="number" step=".001" min="0" max="999999999.999" value="<?=h($row['reorder'])?>" placeholder="Reorder level" aria-label="Reorder level" required></div><div class="col-md-3"><button class="btn btn-outline-secondary remove-ingredient-entry-row" type="button">Remove</button></div></div><?php endforeach;?></div>
            <button class="btn btn-outline-primary btn-sm mb-3" id="add-ingredient-entry-row" type="button">+ Add ingredient row</button>
            <p class="setup-note mb-3">Enter opening stock and reorder level in the same unit. Record later stock changes from Inventory.</p>
            <button class="btn btn-primary">Save Ingredients</button>
          </form>
        </div>
      </article>
    </div>
  </div>
</section>
<?php endif;?>

<?php if($activeSetupSection==='recipes'):?>
<section class="setup-section" id="recipe-uploader">
  <div class="setup-section-heading"><div><span class="setup-section-kicker">03 · Recipe order</span><h2>Set up product recipes</h2><p>Read a per-serving ingredient list, review the result, then save its recipe mapping.</p></div></div>
  <div class="row g-3">
    <div class="col-12">
      <article class="setup-card">
        <div class="setup-card-head"><span class="setup-card-icon" aria-hidden="true">OCR</span><div><h3>Ingredients image uploader</h3><p>Images are processed locally and are not saved to the system.</p></div></div>
        <div class="setup-card-body">
          <form method="post" enctype="multipart/form-data"><?=csrf_field()?><input type="hidden" name="type" value="recipe_ocr"><input type="hidden" name="section" value="recipes">
            <label class="form-label" for="recipe-product">Product</label><select id="recipe-product" class="form-select mb-3" name="product_id" required><option value="">Select product</option><?php foreach($products as $p):?><option value="<?=$p['id']?>" <?=((string)$p['id']===$selectedRecipeProduct?'selected':'')?>><?=h($p['name'])?> — <?=h($p['category_name']??'Uncategorized')?></option><?php endforeach;?></select>
            <div class="setup-upload-box"><label class="form-label" for="recipe-image">Ingredient list image</label><input id="recipe-image" class="form-control" type="file" name="recipe_image" accept="image/jpeg,image/png,image/webp" required><div class="form-text mt-2">JPG, PNG, or WebP · Maximum 8 MB · Use a clear, well-lit image.</div></div>
            <button class="btn btn-primary mt-3" type="submit">Read Ingredient Image</button>
            <p class="form-text mt-2 mb-0">New ingredients are added with zero stock and zero reorder level. Enter actual stock in Inventory after saving.</p>
          </form>
          <?php if($recipeOcrText!==''):?>
          <div class="setup-review">
            <h3 class="h6 fw-bold">Review OCR result</h3>
            <label class="form-label" for="ocr-text">Recognized text</label><textarea id="ocr-text" class="form-control mb-3" rows="5" readonly><?=h($recipeOcrText)?></textarea>
            <?php if($recipeRows && ($recipeRows[0]['name']??'')!==''):?>
            <form method="post" id="confirm-recipe-form"><?=csrf_field()?><input type="hidden" name="type" value="recipe"><input type="hidden" name="section" value="recipes"><input type="hidden" name="product_id" value="<?=h($selectedRecipeProduct)?>"><?php foreach($recipeRows as $row):?><input type="hidden" name="ingredient_ids[]" value="<?=h($row['ingredient_id'])?>"><?php endforeach;?></form>
            <p class="text-muted small">Check every row. New ingredient names, units, and quantities can be corrected before saving.</p>
            <div class="table-responsive mb-3"><table class="table table-sm"><thead><tr><th>Ingredient</th><th>Unit</th><th>Qty / serving</th><th>Inventory</th></tr></thead><tbody>
            <?php foreach($recipeRows as $row):$isExisting=($row['ingredient_id']??'')!=='';?>
            <tr><td><input class="form-control form-control-sm setup-table-input" name="ingredient_names[]" form="confirm-recipe-form" maxlength="120" value="<?=h($row['name'])?>" required <?=$isExisting?'readonly':''?>></td><td><input class="form-control form-control-sm" name="ingredient_units[]" form="confirm-recipe-form" maxlength="20" value="<?=h($row['unit'])?>" required <?=$isExisting?'readonly':''?>></td><td><input class="form-control form-control-sm" name="quantities[]" form="confirm-recipe-form" type="number" step=".0001" min=".0001" max="99999999.9999" value="<?=h($row['quantity'])?>" required></td><td><?=$isExisting?'<span class="setup-status">Existing</span>':'<span class="setup-status setup-status-low">New · 0 stock</span>'?></td></tr>
            <?php endforeach;?>
            </tbody></table></div>
            <?php endif;?>
            <?php if($recipeOcrReview):?>
            <div class="alert alert-warning"><strong>Some lines could not be read. Nothing has been saved.</strong> Make sure each line includes an ingredient name, unit, and quantity, then upload a clearer or corrected image.</div>
            <ul class="mb-3"><?php foreach($recipeOcrReview as $review):?><li><code><?=h($review['line'])?></code> — <?=h($review['reason'])?></li><?php endforeach;?></ul>
            <?php elseif(!$recipeRows || ($recipeRows[0]['name']??'')===''):?>
            <div class="alert alert-warning">No complete ingredient rows were recognized, so nothing can be saved. Try a clearer image with each quantity and unit visible.</div>
            <?php else:?>
            <button class="btn btn-primary" type="submit" form="confirm-recipe-form">Confirm and Save Recipe</button>
            <?php endif;?>
          </div>
          <?php endif;?>
        </div>
      </article>
      <article class="setup-card mt-4" id="manual-recipe">
        <div class="setup-card-head"><span class="setup-card-icon" aria-hidden="true">MAN</span><div><h3>Manual recipe editor</h3><p>Create or replace a product recipe directly without OCR.</p></div></div>
        <div class="setup-card-body">
          <?php if(!$products || !$ingredients):?>
            <div class="setup-empty">Add at least one menu product and one ingredient before mapping a recipe manually.</div>
          <?php else:?>
          <form method="post" action="setup.php?section=recipes<?=($manualRecipeProductId!==''?'&amp;recipe_product='.urlencode($manualRecipeProductId):'')?>#manual-recipe">
            <?=csrf_field()?><input type="hidden" name="type" value="recipe_manual"><input type="hidden" name="section" value="recipes">
            <label class="form-label" for="manual-recipe-product">Product</label>
            <select id="manual-recipe-product" class="form-select mb-3" name="product_id" required onchange="if(this.value){window.location='setup.php?section=recipes&recipe_product='+encodeURIComponent(this.value)+'#manual-recipe';}">
              <option value="">Select product</option>
              <?php foreach($products as $p):?><option value="<?=$p['id']?>" <?=((string)$p['id']===$manualRecipeProductId?'selected':'')?>><?=h($p['name'])?> — <?=h($p['category_name']??'Uncategorized')?></option><?php endforeach;?>
            </select>
            <div class="row g-2 small text-muted fw-semibold d-none d-md-flex mb-2"><div class="col-md-6">Ingredient (base unit)</div><div class="col-md-3">Quantity per serving</div><div class="col-md-3"></div></div>
            <div id="manual-recipe-rows">
              <?php foreach($manualRecipeRows as $row):?>
              <div class="row g-2 align-items-start manual-recipe-row mb-2">
                <div class="col-md-6"><select class="form-select" name="manual_ingredient_ids[]" aria-label="Ingredient" required><option value="">Select ingredient</option><?php foreach($ingredients as $ing):?><option value="<?=$ing['id']?>" <?=((string)$ing['id']===$row['ingredient_id']?'selected':'')?>><?=h($ing['name'])?> (<?=h($ing['unit'])?>)</option><?php endforeach;?></select></div>
                <div class="col-md-3"><input class="form-control" name="manual_quantities[]" type="number" step=".0001" min=".0001" max="99999999.9999" value="<?=h($row['quantity'])?>" placeholder="0.0000" aria-label="Quantity per serving" required></div>
                <div class="col-md-3"><button class="btn btn-outline-secondary remove-manual-recipe-row" type="button">Remove</button></div>
              </div>
              <?php endforeach;?>
            </div>
            <button class="btn btn-outline-primary btn-sm mb-3" id="add-manual-recipe-row" type="button">+ Add ingredient row</button>
            <p class="setup-note mb-3">Saving replaces the selected product's recipe with the rows above.</p>
            <button class="btn btn-primary">Save Manual Recipe</button>
          </form>
          <?php endif;?>
        </div>
      </article>
      <article class="setup-card mt-4" id="saved-recipes">
        <div class="setup-card-head"><span class="setup-card-icon" aria-hidden="true">LST</span><div><h3>Saved recipes &amp; missing recipes</h3><p>Products without recipes will not deduct inventory or generate ML consumption.</p></div></div>
        <div class="setup-card-body">
          <?php if(!$savedRecipesByProduct):?><div class="setup-empty">No menu products found yet.</div><?php else:?>
          <div class="table-responsive"><table class="table table-sm align-middle"><thead><tr><th>Product</th><th>Ingredients per serving</th><th></th></tr></thead><tbody>
          <?php foreach($savedRecipesByProduct as $rec):?>
            <tr>
              <td class="fw-semibold"><?=h($rec['name'])?><?php if(!$rec['is_available']):?> <span class="badge text-bg-secondary">Sold out</span><?php endif;?></td>
              <td><?php if($rec['items']):?><?=implode(', ',array_map(static function($it){return h((float)$it['qty'].' '.$it['unit'].' '.$it['name']);},$rec['items']))?><?php else:?><span class="badge text-bg-warning">No recipe – stock will not be deducted</span><?php endif;?></td>
              <td class="text-end"><a class="btn btn-sm btn-outline-primary" href="setup.php?section=recipes&amp;recipe_product=<?=$rec['id']?>#manual-recipe"><?=$rec['items']?'Edit':'Add recipe'?></a></td>
            </tr>
          <?php endforeach;?>
          </tbody></table></div>
          <?php endif;?>
        </div>
      </article>
    </div>
  </div>
</section>
<?php endif;?>

<?php if($activeSetupSection==='team'):?>
<section class="setup-section" id="team-access">
  <div class="setup-section-heading"><div><span class="setup-section-kicker">04 · Team access</span><h2>Manage team access</h2><p>Create staff accounts and review their assigned roles and status.</p></div></div>
  <div class="row g-3">
    <div class="col-12">
      <article class="setup-card">
        <div class="setup-card-head"><span class="setup-card-icon" aria-hidden="true">04</span><div><h3>Create team access</h3><p>Add a staff account with the appropriate role.</p></div></div>
        <div class="setup-card-body">
          <form method="post"><?=csrf_field()?><input type="hidden" name="type" value="user"><input type="hidden" name="section" value="team">
            <label class="form-label" for="user-full-name">Full name</label><input id="user-full-name" class="form-control mb-3" name="full_name" maxlength="100" value="<?=h($newUserFullName)?>" placeholder="Staff member name" required>
            <label class="form-label" for="user-username">Username</label><input id="user-username" class="form-control mb-3" name="username" maxlength="50" value="<?=h($newUserUsername)?>" placeholder="Choose a username" required>
            <label class="form-label" for="user-password">Password</label><input id="user-password" class="form-control mb-3" name="password" type="password" minlength="8" placeholder="At least 8 characters" required>
            <label class="form-label" for="user-role">System role</label><select id="user-role" class="form-select mb-3" name="role"><option value="waiter" <?=$newUserRole==='waiter'?'selected':''?>>waiter</option><option value="cashier" <?=$newUserRole==='cashier'?'selected':''?>>cashier</option><option value="inventory" <?=$newUserRole==='inventory'?'selected':''?>>inventory</option><option value="head_chef" <?=$newUserRole==='head_chef'?'selected':''?>>head_chef (Head Chef)</option><option value="kitchen_staff" <?=$newUserRole==='kitchen_staff'?'selected':''?>>kitchen_staff (Kitchen Staff)</option><option value="admin" <?=$newUserRole==='admin'?'selected':''?>>admin</option></select>
            <button class="btn btn-primary">Create User</button>
          </form>
          <div class="mt-4">
            <h4 class="h6 fw-bold">Saved team accounts</h4>
            <?php if(!$teamUsers):?><p class="text-muted small mb-0">No accounts are saved yet.</p><?php else:?>
            <div class="table-responsive"><table class="table table-sm align-middle"><thead><tr><th>Name</th><th>Username</th><th>Role</th><th>Active</th><th>Reset password</th><th></th></tr></thead><tbody>
              <?php foreach($teamUsers as $teamUser):$fid='user-update-'.$teamUser['id'];$isSelf=(int)$teamUser['id']===(int)$_SESSION['user']['id'];?>
              <tr>
                <td><?=h($teamUser['full_name'])?><?php if($isSelf):?> <span class="badge text-bg-light border">You</span><?php endif;?></td>
                <td><?=h($teamUser['username'])?><form id="<?=$fid?>" method="post"><?=csrf_field()?><input type="hidden" name="type" value="user_update"><input type="hidden" name="section" value="team"><input type="hidden" name="user_id" value="<?=$teamUser['id']?>"></form></td>
                <td><select class="form-select form-select-sm" name="role" form="<?=$fid?>" aria-label="Role for <?=h($teamUser['username'])?>"><option value="waiter" <?=$teamUser['role_name']==='waiter'?'selected':''?>>waiter</option><option value="cashier" <?=$teamUser['role_name']==='cashier'?'selected':''?>>cashier</option><option value="inventory" <?=$teamUser['role_name']==='inventory'?'selected':''?>>inventory</option><option value="head_chef" <?=$teamUser['role_name']==='head_chef'?'selected':''?>>head_chef</option><option value="kitchen_staff" <?=$teamUser['role_name']==='kitchen_staff'?'selected':''?>>kitchen_staff</option><option value="admin" <?=$teamUser['role_name']==='admin'?'selected':''?>>admin</option></select></td>
                <td><div class="form-check m-0"><input class="form-check-input" type="checkbox" name="is_active" value="1" form="<?=$fid?>" <?=$teamUser['is_active']?'checked':''?> aria-label="Active for <?=h($teamUser['username'])?>"></div></td>
                <td><input class="form-control form-control-sm" type="password" name="new_password" form="<?=$fid?>" minlength="8" placeholder="Optional (8+ chars)" aria-label="New password for <?=h($teamUser['username'])?>"></td>
                <td class="text-end"><button class="btn btn-sm btn-outline-primary" type="submit" form="<?=$fid?>">Save</button></td>
              </tr>
              <?php endforeach;?>
            </tbody></table></div>
            <?php endif;?>
          </div>
        </div>
      </article>
      <article class="setup-card mt-4" id="own-password">
        <div class="setup-card-head"><span class="setup-card-icon" aria-hidden="true">PWD</span><div><h3>Change my password</h3><p>Update the password for your own administrator account.</p></div></div>
        <div class="setup-card-body">
          <form method="post" action="setup.php?section=team#own-password"><?=csrf_field()?><input type="hidden" name="type" value="own_password"><input type="hidden" name="section" value="team">
            <div class="row g-3">
              <div class="col-md-4"><label class="form-label" for="own-current-pw">Current password</label><input id="own-current-pw" class="form-control" type="password" name="current_password" autocomplete="current-password" required></div>
              <div class="col-md-4"><label class="form-label" for="own-new-pw">New password</label><input id="own-new-pw" class="form-control" type="password" name="new_password" minlength="8" autocomplete="new-password" required></div>
              <div class="col-md-4"><label class="form-label" for="own-confirm-pw">Confirm new password</label><input id="own-confirm-pw" class="form-control" type="password" name="confirm_password" minlength="8" autocomplete="new-password" required></div>
            </div>
            <button class="btn btn-primary mt-3">Update My Password</button>
          </form>
        </div>
      </article>
    </div>
  </div>
</section>
<?php endif;?>

<?php if($activeSetupSection==='catalog'):?>
<section class="setup-section" id="catalog">
  <div class="setup-section-heading"><div><span class="setup-section-kicker">05 · Catalog</span><h2>Product catalog</h2><p>Review saved menu products, categories, and prices.</p></div></div>
  <div class="row g-3">
    <div class="col-12">
      <article class="setup-card h-100">
        <div class="setup-card-head"><span class="setup-card-icon" aria-hidden="true">P</span><div><h3>Menu products</h3><p><?=count($products)?> products in your catalog</p></div></div>
        <div class="setup-card-body">
          <?php if($editProduct):?>
          <div class="setup-note mb-3">
            <h4 class="h6 fw-bold mb-3">Edit menu product</h4>
            <form method="post" action="setup.php?section=catalog&amp;edit_product=<?=$editProduct['id']?>#catalog">
              <?=csrf_field()?><input type="hidden" name="type" value="product_update"><input type="hidden" name="section" value="catalog"><input type="hidden" name="product_id" value="<?=$editProduct['id']?>">
              <label class="form-label" for="edit-product-name">Product name</label><input id="edit-product-name" class="form-control mb-2" name="name" maxlength="120" value="<?=h($editProduct['name'])?>" required>
              <div class="row g-2 mb-2">
                <div class="col-md-6"><label class="form-label" for="edit-product-price">Price (₱)</label><input id="edit-product-price" class="form-control" name="price" type="number" step=".01" min="0" max="99999999.99" value="<?=h($editProduct['price'])?>" required></div>
                <div class="col-md-6"><label class="form-label" for="edit-product-category">Category</label><select id="edit-product-category" class="form-select" name="category_id" required><?php foreach($categories as $category):?><option value="<?=$category['id']?>" <?=((string)$category['id']===(string)$editProduct['category_id']?'selected':'')?>><?=h($category['name'])?></option><?php endforeach;?></select></div>
              </div>
              <div class="form-check mb-3"><input id="edit-product-available" class="form-check-input" type="checkbox" name="is_available" value="1" <?=$editProduct['is_available']?'checked':''?>><label class="form-check-label" for="edit-product-available">Available on Waiter POS (uncheck to mark Sold out)</label></div>
              <button class="btn btn-primary btn-sm">Save Changes</button> <a class="btn btn-outline-secondary btn-sm" href="setup.php?section=catalog#catalog">Cancel</a>
            </form>
          </div>
          <?php endif;?>
          <?php if(!$products):?><div class="setup-empty">No products yet. Add your first menu product above.</div><?php else:?>
          <div class="table-responsive"><table class="table align-middle"><thead><tr><th>Product</th><th>Category</th><th class="text-end">Price</th><th>Status</th><th></th></tr></thead><tbody>
          <?php foreach($products as $p):?><tr><td class="fw-semibold"><?=h($p['name'])?></td><td><?=h($p['category_name']??'Uncategorized')?></td><td class="text-end text-nowrap">₱<?=number_format($p['price'],2)?></td><td><span class="setup-status <?=$p['is_available']?'':'setup-status-low'?>"><?=$p['is_available']?'Available':'Sold out'?></span></td><td class="text-end"><a class="btn btn-sm btn-outline-primary" href="setup.php?section=catalog&amp;edit_product=<?=$p['id']?>#catalog">Edit</a></td></tr><?php endforeach;?>
          </tbody></table></div>
          <?php endif;?>
        </div>
      </article>
    </div>
  </div>
</section>
<?php endif;?>

<?php if($activeSetupSection==='stock'):?>
<section class="setup-section" id="stock">
  <div class="setup-section-heading"><div><span class="setup-section-kicker">06 · Stock</span><h2>Ingredient stock</h2><p>Review stock against reorder levels and update ingredient details.</p></div></div>
  <div class="row g-3">
    <div class="col-12" id="ingredient-list">
      <article class="setup-card h-100">
        <div class="setup-card-head"><span class="setup-card-icon" aria-hidden="true">I</span><div><h3>Inventory ingredients</h3><p><?=count($ingredients)?> ingredients · reorder levels shown below</p></div></div>
        <div class="setup-card-body">
          <?php if($editIngredient):?>
          <div class="setup-note mb-3">
            <h4 class="h6 fw-bold mb-3">Edit ingredient details</h4>
            <form method="post" action="setup.php?section=stock&amp;edit_ingredient=<?=$editIngredient['id']?>#stock">
              <?=csrf_field()?><input type="hidden" name="type" value="ingredient_update"><input type="hidden" name="section" value="stock"><input type="hidden" name="ingredient_id" value="<?=$editIngredient['id']?>">
              <label class="form-label" for="edit-ingredient-name">Name</label><input id="edit-ingredient-name" class="form-control mb-2" name="name" maxlength="120" value="<?=h($editIngredient['name'])?>" required>
              <label class="form-label" for="edit-ingredient-unit">Unit</label><input id="edit-ingredient-unit" class="form-control mb-2" name="unit" maxlength="20" value="<?=h($editIngredient['unit'])?>" required>
              <label class="form-label" for="edit-ingredient-reorder">Reorder level</label><input id="edit-ingredient-reorder" class="form-control mb-2" name="reorder" type="number" step=".001" min="0" value="<?=h($editIngredient['reorder_level'])?>" required>
              <p class="small mb-3">Current stock is changed in Inventory. Changing a unit does not convert current stock or recipe quantities; update those values if needed.</p>
              <button class="btn btn-primary btn-sm">Save Changes</button> <a class="btn btn-outline-secondary btn-sm" href="setup.php?section=stock#stock">Cancel</a>
            </form>
          </div>
          <?php endif;?>
          <?php if(!$ingredients):?><div class="setup-empty">No inventory ingredients yet. Add ingredients in the Ingredients section or create them from a recipe image.</div><?php else:?>
          <div class="table-responsive"><table class="table"><thead><tr><th>Ingredient</th><th>Unit</th><th>Current stock</th><th>Reorder at</th><th>Status</th><th></th></tr></thead><tbody>
          <?php foreach($ingredients as $i):$isLow=(float)$i['current_stock']<=(float)$i['reorder_level'];?>
          <tr><td class="fw-semibold"><?=h($i['name'])?></td><td><?=h($i['unit'])?></td><td><?=h($i['current_stock'])?></td><td><?=h($i['reorder_level'])?></td><td><span class="setup-status <?=$isLow?'setup-status-low':''?>"><?=$isLow?'Reorder':'In stock'?></span></td><td><a class="btn btn-sm btn-outline-primary" href="setup.php?section=stock&amp;edit_ingredient=<?=$i['id']?>#stock">Edit</a></td></tr>
          <?php endforeach;?>
          </tbody></table></div>
          <?php endif;?>
        </div>
      </article>
    </div>
  </div>
</section>
<?php endif;?>
<?php if($activeSetupSection==='audit'):?>
<section class="setup-section" id="audit">
  <div class="setup-section-heading"><div><span class="setup-section-kicker">07 · Audit log</span><h2>System audit trail</h2><p>Latest 200 recorded logins, order actions, inventory movements, setup changes, and ML operations.</p></div></div>
  <div class="row g-3">
    <div class="col-12">
      <article class="setup-card">
        <div class="setup-card-head"><span class="setup-card-icon" aria-hidden="true">LOG</span><div><h3>Audit history</h3><p><?=count($auditLogs)?> record(s) shown</p></div></div>
        <div class="setup-card-body">
          <form method="get" action="setup.php" class="row g-2 align-items-end mb-3">
            <input type="hidden" name="section" value="audit">
            <div class="col-sm-8 col-md-6"><label class="form-label" for="audit-search">Filter action or details</label><input id="audit-search" class="form-control" name="q" value="<?=h($auditSearch)?>" placeholder="e.g. void, order, login, ml"></div>
            <div class="col-sm-4 col-md-2"><button class="btn btn-primary w-100" type="submit">Filter</button></div>
            <?php if($auditSearch!==''):?><div class="col-sm-4 col-md-2"><a class="btn btn-outline-secondary w-100" href="setup.php?section=audit">Clear</a></div><?php endif;?>
          </form>
          <?php if(!$auditLogs):?><div class="setup-empty">No audit log entries match this filter.</div><?php else:?>
          <div class="table-responsive"><table class="table table-sm table-striped"><thead><tr><th>Time</th><th>User</th><th>Action</th><th>Details</th></tr></thead><tbody>
          <?php foreach($auditLogs as $log):$actor=$log['full_name']?($log['full_name'].' ('.$log['username'].')'):'System';?>
          <tr><td class="text-nowrap"><?=h($log['created_at'])?></td><td class="text-nowrap"><?=h($actor)?></td><td><code><?=h($log['action'])?></code></td><td><?=h($log['details']?:'—')?></td></tr>
          <?php endforeach;?>
          </tbody></table></div>
          <?php endif;?>
        </div>
      </article>
    </div>
  </div>
</section>
<?php endif;?>
</div>
<script>
function setupDynamicRows(containerId,addBtnId,rowSelector,removeBtnSelector){
  const container=document.getElementById(containerId);
  const addBtn=document.getElementById(addBtnId);
  if(!container || !addBtn){ return; }
  addBtn.addEventListener('click',function(){
    const firstRow=container.querySelector(rowSelector);
    if(!firstRow){ return; }
    const row=firstRow.cloneNode(true);
    row.querySelectorAll('input,select').forEach(function(field){ field.value=''; });
    container.appendChild(row);
  });
  container.addEventListener('click',function(event){
    const removeButton=event.target.closest(removeBtnSelector);
    if(!removeButton){ return; }
    const row=removeButton.closest(rowSelector);
    if(container.querySelectorAll(rowSelector).length>1){
      row.remove();
    } else {
      row.querySelectorAll('input,select').forEach(function(field){ field.value=''; });
    }
  });
}
setupDynamicRows('ingredient-entry-rows','add-ingredient-entry-row','.ingredient-entry-row','.remove-ingredient-entry-row');
setupDynamicRows('manual-recipe-rows','add-manual-recipe-row','.manual-recipe-row','.remove-manual-recipe-row');
</script>
<?php require __DIR__.'/includes/footer.php'; ?>
