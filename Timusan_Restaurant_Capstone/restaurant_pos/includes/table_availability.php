<?php

function load_dining_table_availability(PDO $pdo): array
{
  $tables=$pdo->query("SELECT id,table_name,table_group,min_capacity,max_capacity,parent_table_id FROM dining_tables WHERE is_bookable=1 ORDER BY CASE table_group WHEN 'R Tables (max 4)' THEN 1 WHEN 'R Tables (6-8)' THEN 2 WHEN 'Conference rooms' THEN 3 WHEN 'A Tables (max 2)' THEN 4 WHEN 'A Tables (6-9)' THEN 5 ELSE 6 END,parent_table_id IS NOT NULL,table_name")->fetchAll();
  if(!$tables){ return []; }

  $activeOrders=$pdo->query("SELECT table_id,COUNT(*) AS order_count FROM orders WHERE table_id IS NOT NULL AND status IN ('open','submitted') GROUP BY table_id")->fetchAll();
  $activeByTable=[];
  foreach($activeOrders as $row){ $activeByTable[(int)$row['table_id']]=(int)$row['order_count']; }

  $childrenByParent=[];
  foreach($tables as $table){
    if($table['parent_table_id']!==null){ $childrenByParent[(int)$table['parent_table_id']][]=(int)$table['id']; }
  }

  foreach($tables as &$table){
    $id=(int)$table['id'];
    $parentId=$table['parent_table_id']===null?null:(int)$table['parent_table_id'];
    $table['is_room_parent']=$parentId===null && !empty($childrenByParent[$id]);
    $table['is_room_section']=$parentId!==null;
    $table['capacity_label']=$table['min_capacity']!==null
      ? (int)$table['min_capacity'].'-'.(int)$table['max_capacity'].' pax'
      : 'Max '.(int)$table['max_capacity'].' pax';
    $table['can_add_order']=false;
    $ownOrders=$activeByTable[$id]??0;

    if($parentId!==null){
      if(($activeByTable[$parentId]??0)>0){
        $table['availability_label']='Room occupied';
        $table['is_available']=false;
      } elseif($ownOrders>0){
        $table['availability_label']='Occupied';
        $table['is_available']=false;
        $table['can_add_order']=$ownOrders===1;
      } else {
        $table['availability_label']='Available';
        $table['is_available']=true;
      }
    } elseif($table['is_room_parent']){
      $sectionOrders=0;
      foreach($childrenByParent[$id] as $childId){ $sectionOrders+=$activeByTable[$childId]??0; }
      if($ownOrders>0){
        $table['availability_label']='Occupied';
        $table['is_available']=false;
        $table['can_add_order']=$ownOrders===1 && $sectionOrders===0;
      } elseif($sectionOrders>0){
        $table['availability_label']='Partially occupied';
        $table['is_available']=false;
      } else {
        $table['availability_label']='Available';
        $table['is_available']=true;
      }
    } else {
      $table['availability_label']=$ownOrders>0?'Occupied':'Available';
      $table['is_available']=$ownOrders===0;
      $table['can_add_order']=$ownOrders===1;
    }

    $table['display_name']=$table['is_room_parent']?$table['table_name'].' (whole room)':$table['table_name'];
  }
  unset($table);

  return $tables;
}

function lock_dining_table_group(PDO $pdo, int $tableId): array
{
  if(!$pdo->inTransaction()){ throw new LogicException('Table booking checks require an active transaction.'); }

  $lookup=$pdo->prepare('SELECT id,parent_table_id,is_bookable FROM dining_tables WHERE id=?');
  $lookup->execute([$tableId]);
  $selected=$lookup->fetch();
  if(!$selected){
    throw new DomainException('That table no longer exists. Choose another option.');
  }

  $rootId=$selected['parent_table_id']===null?$tableId:(int)$selected['parent_table_id'];
  $groupLock=$pdo->prepare('SELECT id,parent_table_id FROM dining_tables WHERE id=? OR parent_table_id=? ORDER BY id FOR UPDATE');
  $groupLock->execute([$rootId,$rootId]);
  $groupRows=$groupLock->fetchAll();
  $groupIds=array_map(static function(array $row): int { return (int)$row['id']; },$groupRows);
  if(!in_array($tableId,$groupIds,true)){
    throw new DomainException('That table no longer exists. Choose another available option.');
  }

  return [$selected,$rootId,$groupRows];
}

function lock_dining_table_for_order(PDO $pdo, int $tableId): ?int
{
  list($selected,$rootId,$groupRows)=lock_dining_table_group($pdo,$tableId);
  if((int)$selected['is_bookable']!==1){
    throw new DomainException('Choose an available dine-in table or use Takeout.');
  }

  $isWholeRoom=$selected['parent_table_id']===null && count($groupRows)>1;
  $groupIds=array_map(static function(array $row): int { return (int)$row['id']; },$groupRows);
  $conflictingIds=$isWholeRoom?$groupIds:($rootId===$tableId?[$tableId]:[$rootId,$tableId]);
  $placeholders=implode(',',array_fill(0,count($conflictingIds),'?'));
  $active=$pdo->prepare("SELECT id,table_id FROM orders WHERE table_id IN ($placeholders) AND status IN ('open','submitted') ORDER BY id FOR UPDATE");
  $active->execute($conflictingIds);
  $activeOrders=$active->fetchAll();
  if(!$activeOrders){ return null; }

  if($isWholeRoom && count($activeOrders)===1 && (int)$activeOrders[0]['table_id']===$tableId){
    return (int)$activeOrders[0]['id'];
  }
  if($isWholeRoom && count($activeOrders)>0){
    throw new DomainException('This room has active section orders. Choose the occupied section to add items to its order.');
  }
  if($rootId!==$tableId){
    foreach($activeOrders as $order){
      if((int)$order['table_id']===$rootId){
        throw new DomainException('The whole room is occupied. Select its whole-room option to add items to that order.');
      }
    }
  }
  if(count($activeOrders)===1 && (int)$activeOrders[0]['table_id']===$tableId){
    return (int)$activeOrders[0]['id'];
  }
  if(count($activeOrders)>1){
    throw new DomainException('Multiple active orders conflict with this table. Ask a manager to resolve them before adding items.');
  }
  throw new DomainException('This table is unavailable. Choose the table with its active order or use Takeout.');
}
